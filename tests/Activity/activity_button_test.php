<?php
/*
 * The activity button: what waits for the admin and for a restaurant, who may see it, "I'm on it" between
 * colleagues, what is done from it, and one refund followed from the customer to the store to E-Ride.
 * Through the real app, portal and admin requests. Rolled back.
 *   php tests/Activity/activity_button_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use App\StaffActivity\Line;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\AdminModule\Lib\BusinessPulse;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreItem;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Lib\StoreTeam;
use Modules\StoreManagement\Service\StoreRefundService;
use Modules\TripManagement\Entities\SafetyAlert;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\Role;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\AdminCity;
use Modules\ZoneManagement\Lib\Cities;

run(function () {
    $manager = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::connection()->getName()]);
    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
    $manager->begin(DB::connection()->getName(), 1);
    Http::fake(fn() => Http::response(['access_token' => 't', 'expires_in' => 3600], 200));
    \Modules\ZoneManagement\Lib\CityList::seed();
    onlyTestZones();
    // The local database's own things are put aside.
    DB::table('trip_requests')->where('current_status', PENDING)->update(['current_status' => CANCELLED]);
    DB::table('safety_alerts')->update(['status' => 'solved']);
    DB::table('store_refunds')->delete();
    DB::table('store_orders')->update(['status' => StoreOrder::CANCELLED]);
    DB::table('staff_activity_claims')->delete();
    $set = function (string $key, $value, string $type) {
        DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => $type])->delete();
        DB::table('business_settings')->insert(['id' => (string)Str::uuid(), 'key_name' => $key, 'settings_type' => $type, 'value' => json_encode((string)$value), 'created_at' => now(), 'updated_at' => now()]);
        \App\Lib\BusinessSettingCache::flush();
        Cache::flush();
    };
    DB::table('business_settings')->whereIn('settings_type', [STORE_SETTINGS, \App\StaffActivity\Settings::TYPE])->where('key_name', '!=', 'store_order_parcel_category_id')->delete();
    $set('store_ordering_status', 1, STORE_SETTINGS);
    DB::table('settings')->where(['key_name' => 'fapshi', 'settings_type' => 'payment_config'])->update(['is_active' => 1]);

    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    $far = testZone('Douala', 4.05, 9.70, 14);
    $city = fn(string $n) => City::where('name', $n)->firstOrFail();
    $city('Bamenda')->forceFill(['zone_id' => $zone->id, 'status' => City::OPEN])->save();
    $city('Douala')->forceFill(['zone_id' => $far->id, 'status' => City::OPEN])->save();
    Cities::forget();
    app(\Modules\ZoneManagement\Service\CityTagger::class)->run();

    $clean = function () {
        Cache::flush();
        (new ReflectionProperty(BusinessPulse::class, 'memo'))->setValue(null, []);
        AdminCity::stop();
    };
    $ask = function (string $uri, $who, string $query = '') use ($clean) {
        $clean();
        [$code, $body] = admin('GET', $uri . $query, [], $who);
        AdminCity::stop();
        $d = json_decode($body, true) ?? [];
        $d['code'] = $code;
        $d['lines'] = collect($d['groups'] ?? [])->flatMap(fn($rows, $g) => collect($rows)->map(fn($l) => $l + ['g' => $g]))->keyBy('id');
        return $d;
    };
    $store = fn($who, string $q = '') => $ask('/partner/activity', $who, $q);
    $office = fn($who, string $q = '') => $ask('/admin/activity', $who, $q);
    $boss = person('Head Office', 'super-admin');
    $eats = person('Ngwe', 'customer', ['fcm_token' => 'tok', 'current_language_key' => 'en']);

    $modules = ['dashboard', 'trip_management', 'store_management', 'place_management'];
    $staff = function (string $name, array $modules, array $cities = []) use ($boss) {
        Illuminate\Support\Facades\Auth::guard('web')->setUser($boss);
        $role = Role::create(['name' => $name . ' ' . uniqid(), 'modules' => $modules, 'is_active' => 1]);
        $u = person($name, 'admin-employee');
        $u->forceFill(['role_id' => $role->id])->save();
        foreach ($modules as $m) {
            $u->moduleAccess()->create(['role_id' => $role->id, 'module_name' => $m, 'view' => 1, 'add' => 1, 'update' => 1, 'delete' => 1, 'log' => 1, 'export' => 1]);
        }
        foreach ($cities as $c) {
            DB::table('employee_cities')->insert(['user_id' => $u->id, 'city_id' => $c, 'created_at' => now(), 'updated_at' => now()]);
        }
        return $u->fresh();
    };
    $foodOnly = $staff('Food desk', ['store_management']);
    $inDouala = $staff('Douala manager', $modules, [$city('Douala')->id]);
    $inBamenda = $staff('Bamenda manager', $modules, [$city('Bamenda')->id]);

    $makeStore = function (string $name, float $lat = 5.96, float $lng = 10.15, ?Store $parent = null) use ($zone) {
        $owner = person($name . ' owner', PARTNER_USER_TYPE);
        Store::create(['user_id' => $owner->id, 'name' => $name, 'type' => 'restaurant', 'phone' => '677000001', 'address' => 'Commercial Avenue', 'latitude' => $lat, 'longitude' => $lng,
            'zone_id' => $zone->id, 'is_active' => 1, 'is_open' => 1, 'default_prep_minutes' => 25, 'slug' => Str::slug($name) . '-' . Str::lower(Str::random(5))]);
        $s = Store::where('user_id', $owner->id)->first();
        $parent && $s->forceFill(['parent_id' => $parent->id, 'branch_name' => $name])->save();
        return [$s->fresh(), $owner];
    };
    [$mama, $mamaOwner] = $makeStore('Mama Achu');
    [$branch, $branchOwner] = $makeStore('Nkwen', 5.965, 10.16, $mama);
    [$papa, $papaOwner] = $makeStore('Papa Grill');
    foreach ([[$mama, 'Achu', 3000], [$mama, 'Jollof', 1500], [$papa, 'Fish', 2500]] as [$s, $n, $p]) {
        StoreItem::create(['store_id' => $s->id, 'name' => $n, 'price' => $p, 'is_available' => 1, 'image' => 'x.png']);
    }
    $dish = fn(string $n) => StoreItem::where('name', $n)->whereIn('store_id', [$mama->id, $papa->id])->first();
    $order = function (Store $s, string $status, array $more = [], string $what = 'Achu') use ($eats, $zone, $dish) {
        $d = $dish($what);
        $o = StoreOrder::create($more + ['customer_id' => $eats->id, 'store_id' => $s->id, 'zone_id' => $zone->id, 'status' => $status, 'fulfilment' => 'pickup', 'items_subtotal' => $d->price, 'delivery_fee' => 0, 'total' => $d->price,
            'payment_method' => 'fapshi', 'payment_status' => 'unpaid', 'paid_to' => 'eride', 'drop_address' => 'Up Station', 'drop_latitude' => 5.95, 'drop_longitude' => 10.16, 'receiver_name' => 'Ngwe', 'receiver_phone' => $eats->phone, 'placed_at' => now(), 'arrive_at' => now()->addHour()]);
        $o->items()->create(['store_item_id' => $d->id, 'name' => $d->name, 'unit_price' => $d->price, 'quantity' => 1, 'line_total' => $d->price]);
        return StoreOrder::find($o->id);
    };
    $login = function (string $name, string $role) use ($mama) {
        StoreTeam::add($mama, ['name' => $name, 'email' => $email = strtolower($name) . '.' . uniqid() . '@test.invalid', 'password' => 'secret-pass-1', 'role' => $role]);
        return \Modules\UserManagement\Entities\User::where('email', $email)->firstOrFail();
    };
    $sales = $login('Mary', 'sales');
    $john = $login('John', 'manager');

    /* ---------------------------------------------------------------- 1. nothing, then an order */
    $d = $store($mamaOwner);
    check('a quiet restaurant: nothing now', $d['code'] === 200 && $d['count'] === 0 && $d['ring'] === [], $d);
    $new = $order($mama, StoreOrder::AWAITING_CONFIRMATION);
    $d = $store($mamaOwner);
    $l = $d['lines']['order_new:' . $new->id] ?? null;
    check('a new order: now, ringing, with the five minutes and the sum', $l && $l['g'] === 'now' && $d['ring'] === ['order_new:' . $new->id] && $d['count'] === 1 && str_contains($l['money_text'], '3,000')
        && abs(now()->diffInSeconds(Carbon::parse($l['by']), false) - 300) < 20, $d);
    check('it says what was ordered and opens that order on the board', str_contains($l['text'], '1 Achu') && str_ends_with($l['url'], '#order-' . $new->id), $l);
    check('confirm with the store\'s usual minutes, or others', $l['actions'][0]['pick']['value'] === 25 && collect($l['actions'][0]['pick']['options'])->pluck('v')->contains(45), $l['actions'][0]);
    $confirm = $l['actions'][0];
    $b = $store($mamaOwner, '?v=' . $d['v']);
    check('the same answer again is only "same"', ($b['same'] ?? false) === true && !isset($b['groups']) && $b['v'] === $d['v'], $b);
    check('another restaurant does not see it', $store($papaOwner)['count'] === 0);
    $atBranch = $order($branch, StoreOrder::AWAITING_CONFIRMATION, [], 'Jollof');
    $d = $store($branchOwner);
    $o = $store($mamaOwner);
    check('a branch sees its own, the owner sees both and which branch', $d['count'] === 1 && isset($d['lines']['order_new:' . $atBranch->id]) && $o['count'] === 2 && str_contains($o['lines']['order_new:' . $atBranch->id]['text'], 'Nkwen'), $d);

    /* ---------------------------------------------------------------- 2. "I'm on it" */
    $id = 'order_new:' . $new->id;
    [$code] = admin('POST', '/partner/activity', ['item' => $id, 'on' => 1], $sales);
    $d = $store($sales);
    check('Mary takes it: still in her Now, no longer ringing', $code === 200 && $d['lines'][$id]['g'] === 'now' && $d['lines'][$id]['taken'] === ['by' => 'Mary', 'mine' => true] && !in_array($id, $d['ring'], true), $d['lines'][$id]);
    $d = $store($john);
    check('John sees "Mary is on it", under In progress, quiet', $d['lines'][$id]['g'] === 'progress' && $d['lines'][$id]['taken'] === ['by' => 'Mary', 'mine' => false] && !in_array($id, $d['ring'], true), $d['lines'][$id]);
    [$code, $body] = admin('POST', '/partner/activity', ['item' => $id, 'on' => 1], $john);
    check('two people cannot take the same one', $code === 409 && str_contains($body, 'Mary is already on it'), $body);
    [$code] = admin('POST', '/partner/activity', ['item' => $id, 'on' => 1, 'over' => 1], $john);
    check('but John may take it over', $code === 200 && $store($sales)['lines'][$id]['taken']['by'] === 'John');
    admin('POST', '/partner/activity', ['item' => $id, 'on' => 0], $sales);
    check('Mary cannot let go what John holds', $store($sales)['lines'][$id]['taken']['by'] === 'John');
    $new->forceFill(['placed_at' => now()->subMinutes(4)])->save();
    $d = $store($sales);
    check('its last minute: it rings for everyone again, except John', $d['lines'][$id]['g'] === 'now' && in_array($id, $d['ring'], true) && !in_array($id, $store($john)['ring'], true), $d['lines'][$id]);
    DB::table('staff_activity_claims')->update(['until' => now()->subMinute()]);
    $new->forceFill(['placed_at' => now()])->save();
    $d = $store($sales);
    check('taken and forgotten: free again after the time set', $d['lines'][$id]['taken'] === null && in_array($id, $d['ring'], true));
    check('"I am on it" is not in the team\'s history', !DB::table('store_staff_activity')->where('action', 'like', 'activity%')->exists());
    [$code] = admin('POST', '/partner/activity', ['item' => 'x<script>', 'on' => 1], $john);
    check('nonsense is refused', !in_array($code, [200, 500], true), $code);
    check('it is kept for this restaurant only', DB::table('staff_activity_claims')->pluck('scope')->all() === ['store:' . $mama->id]);

    /* ---------------------------------------------------------------- 3. done from the button */
    $path = parse_url($confirm['url'], PHP_URL_PATH);
    [$code, $body] = admin('POST', substr($path, strpos($path, '/partner')), ['prep_minutes' => 30], $sales);
    $new->refresh();
    check('confirmed from the button, with 30 minutes', $code === 200 && $new->status === StoreOrder::AWAITING_PAYMENT && $new->prep_minutes === 30, [$body, $new->prep_minutes]);
    $d = $store($mamaOwner);
    check('it moves on: the customer pays, in progress', !isset($d['lines'][$id]) && $d['lines']['order_pay:' . $new->id]['g'] === 'progress', $d['lines']->keys());
    $new->forceFill(['status' => StoreOrder::ACCEPTED, 'payment_status' => 'paid', 'paid_at' => now()->subMinutes(30), 'ready_at' => now()->addMinutes(3)])->save();
    $l = $store($mamaOwner)['lines']['order_cooking:' . $new->id] ?? null;
    check('in the kitchen, with the time it must be ready', $l && $l['g'] === 'progress' && $l['by'] !== null && $l['actions'][0]['label'] === 'It is ready', $l);
    $new->forceFill(['ready_at' => now()->subMinute()])->save();
    $d = $store($mamaOwner);
    check('late: it comes to Now and sounds once', $d['lines']['order_cooking:' . $new->id]['g'] === 'now' && in_array('order_cooking:' . $new->id, $d['chime'], true), $d['chime']);
    [$code] = admin('POST', "/partner/orders/{$new->id}/ready", [], $sales);
    check('"It is ready": the customer now has to come with the code', $code === 200 && ($store($mamaOwner)['lines']['order_wait_customer:' . $new->id]['g'] ?? null) === 'progress');
    $waits = $order($mama, StoreOrder::RIDER_REQUESTED, ['fulfilment' => 'delivery', 'delivered_by' => 'rider', 'payment_status' => 'paid', 'rider_attempts' => 1, 'rider_requested_at' => now()->subMinutes(3), 'arrive_at' => null]);
    check('looking for a rider: in progress', $store($mamaOwner)['lines']['order_rider_wait:' . $waits->id]['g'] === 'progress');
    $waits->forceFill(['rider_attempts' => 3])->save();
    $l = $office($boss)['lines']['food_no_rider:' . $waits->id] ?? null;
    check('called three times: Now for the restaurant and for E-Ride, with whom to call', $store($mamaOwner)['lines']['order_rider_wait:' . $waits->id]['g'] === 'now' && $l && $l['g'] === 'now' && collect($l['actions'])->pluck('label')->all() === ['Call the store', 'Call the customer'], $l);

    /* ---------------------------------------------------------------- 4. one refund, end to end */
    $given = $order($mama, StoreOrder::DELIVERED, ['payment_status' => 'paid', 'paid_at' => now()->subHours(2), 'delivered_at' => now()->subHour(), 'placed_at' => now()->subHours(2), 'accepted_at' => now()->subHours(2), 'prep_minutes' => 20, 'settled_at' => now()->subHour()]);
    [$code, $body] = api('POST', "/api/customer/store-orders/{$given->id}/refund", ['reason' => 'missing'], $eats);
    $r = StoreRefund::where('store_order_id', $given->id)->first();
    check('the customer asks for their money', $code === 200 && $r?->status === StoreRefund::ASKED, $body);
    $mine = function () use ($eats) {
        Cache::flush();
        [, $b] = api('GET', '/api/customer/activity', [], $eats);
        return collect($b['data']['items'] ?? $b['data'] ?? [])->first(fn($i) => is_array($i) && str_starts_with($i['kind'] ?? '', 'food_refund'));
    };
    $c = $mine();
    check('it is in the customer\'s own activity', $c && $c['kind'] === 'food_refund', $c);
    $l = $store($mamaOwner)['lines']['refund_answer:' . $r->id] ?? null;
    check('the restaurant: Now, with the 24 hours, and only a link', $l && $l['g'] === 'now' && $l['by'] === $r->answer_by->toIso8601String() && $l['actions'] === [] && str_ends_with($l['url'], '/partner/refunds'), $l);
    check('Mary (sales) does not see money, John (manager) does', !isset($store($sales)['lines']['refund_answer:' . $r->id]) && isset($store($john)['lines']['refund_answer:' . $r->id]));
    $l = $office($boss)['lines']['food_refund_store:' . $r->id . ':asked'] ?? null;
    check('E-Ride sees it is the store\'s turn, and how long', $l && $l['g'] === 'progress' && str_contains($l['title'], 'Mama Achu') && $l['by'] !== null, $l);
    $r->forceFill(['answer_by' => now()->subMinute()])->save();
    app(StoreRefundService::class)->tick();
    $r->refresh();
    $d = $office($boss);
    $l = $d['lines']['food_refund:' . $r->id . ':to_decide'] ?? null;
    check('not answered in time: it is in E-Ride\'s Now, by itself', $r->status === StoreRefund::TO_DECIDE && $l && $l['g'] === 'now' && str_contains($l['title'], 'decide the refund') && $l['actions'] === [], $d['lines']->keys());
    check('and gone from the restaurant\'s', !isset($store($mamaOwner)['lines']['refund_answer:' . $r->id]));
    app(StoreRefundService::class)->decide($r, $boss, 3000, 'store', 'The achu was missing');
    $r->refresh();
    $l = $office($boss)['lines']['food_refund:' . $r->id . ':to_send'] ?? null;
    check('decided: E-Ride must send it, with the time', $r->status === StoreRefund::TO_SEND && $r->sender === 'eride' && $l && $l['g'] === 'now' && $l['by'] !== null, [$r->only(['status', 'sender']), $l]);
    app(StoreRefundService::class)->markSent($r, $boss, 'eride', 'MP261227.1');
    $d = $office($boss);
    $c = $mine();
    check('sent: gone from everybody\'s button, and the customer is asked whether it came', !$d['lines']->keys()->contains(fn($k) => str_contains($k, $r->id)) && $c && $c['kind'] === 'food_refund_sent' && $c['group'] === 'now', $c);

    /* ---------------------------------------------------------------- 5. the admin's own */
    $trip = function (string $name, $zoneId, int $minutes, array $more = []) use ($eats) {
        $t = new TripRequest;
        $t->forceFill($more + ['customer_id' => $eats->id, 'zone_id' => $zoneId, 'type' => RIDE_REQUEST, 'ride_request_type' => 'regular', 'current_status' => PENDING, 'payment_method' => 'fapshi', 'estimated_fare' => 800, 'actual_fare' => 800, 'estimated_distance' => 2, 'entrance' => null, 'note' => $name])->save();
        $t = TripRequest::where('note', $name)->where('customer_id', $eats->id)->firstOrFail();
        DB::table('trip_requests')->where('id', $t->id)->update(['created_at' => now()->subMinutes($minutes)]);
        return $t->fresh();
    };
    $b1 = $trip('bamenda', $zone->id, 9);
    $young = $trip('young', $zone->id, 2);
    $d1 = $trip('douala', $far->id, 8);
    $sick = $trip('sick', $zone->id, 6, ['is_health_ride' => 1]);
    $d = $office($boss);
    check('a trip without a driver after 5 minutes, not before', isset($d['lines']['trip_waiting:' . $b1->id]) && !isset($d['lines']['trip_waiting:' . $young->id]), $d['lines']->keys());
    check('an emergency ride rings, an ordinary one sounds once', in_array('trip_waiting:' . $sick->id, $d['ring'], true) && in_array('trip_waiting:' . $b1->id, $d['chime'], true), [$d['ring'], $d['chime']]);
    SafetyAlert::create(['trip_request_id' => $b1->id, 'sent_by' => $eats->id, 'number_of_alert' => 2, 'status' => PENDING, 'trip_status_when_make_alert' => 'ongoing', 'alert_location' => 'Commercial Avenue']);
    $sos = SafetyAlert::where('trip_request_id', $b1->id)->first();
    $d = $office($boss);
    check('an SOS comes first of all, with the number to call', $d['groups']['now'][0]['id'] === 'sos:' . $sos->id && $d['ring'][0] === 'sos:' . $sos->id && $d['groups']['now'][0]['actions'][0]['tel'] === $eats->phone, $d['groups']['now'][0]);
    check('then the emergency ride', $d['groups']['now'][1]['id'] === 'trip_waiting:' . $sick->id, collect($d['groups']['now'])->pluck('id'));
    $m = $office($inDouala);
    check('the Douala manager sees Douala only', isset($m['lines']['trip_waiting:' . $d1->id]) && !isset($m['lines']['trip_waiting:' . $b1->id]) && !isset($m['lines']['sos:' . $sos->id]) && !isset($m['lines']['food_no_rider:' . $waits->id]), $m['lines']->keys());
    $m = $office($inBamenda);
    check('the Bamenda manager Bamenda', isset($m['lines']['trip_waiting:' . $b1->id], $m['lines']['sos:' . $sos->id], $m['lines']['food_no_rider:' . $waits->id]) && !isset($m['lines']['trip_waiting:' . $d1->id]), $m['lines']->keys());
    $f = $office($foodOnly);
    check('the food desk sees food, no trips', $f['code'] === 200 && isset($f['lines']['food_no_rider:' . $waits->id]) && !$f['lines']->keys()->contains(fn($k) => preg_match('/^(trip|sos|deposit|money)/', $k)), $f['lines']->keys());
    [$code] = admin('POST', '/admin/activity', ['item' => 'sos:' . $sos->id, 'on' => 1], $inBamenda);
    $l = $office($boss)['lines']['sos:' . $sos->id];
    check('the manager is on the SOS: head office sees who', $code === 200 && $l['taken']['by'] === 'Bamenda manager Test' && $l['g'] === 'progress', $l);
    check('nothing is said twice: once by itself, once in a count', $d['lines']->keys()->intersect(['counted:trips_waiting', 'counted:food_refunds'])->isEmpty());
    foreach (range(1, 9) as $i) {
        $trip('many' . $i, $zone->id, 20);
    }
    $d = $office($boss);
    check('many at once: eight lines, then "and more", and the count is right', $d['lines']->keys()->filter(fn($k) => str_starts_with($k, 'trip_waiting:'))->count() === 8 && $d['lines']['trip_waiting_more:all']['count'] === 4, $d['lines']->keys());
    $money = $d['lines']->merge($store($mamaOwner)['lines'])->filter(fn($l) => collect($l['actions'])->contains(fn($a) => preg_match('/refund|pay|sent|decide|reject|money/', $a['url'] ?? '')));
    check('no button sends money or refuses', $money->isEmpty(), $money);

    /* ---------------------------------------------------------------- 6. what E-Ride noticed */
    foreach (range(1, 2) as $i) {
        $order($mama, StoreOrder::REJECTED, ['cancelled_by' => 'partner', 'cancel_reason' => translate(key: 'An item is sold out', locale: 'fr')], 'Jollof');
        $order($papa, StoreOrder::REJECTED, ['cancelled_by' => 'timeout', 'cancel_reason' => 'x'], 'Fish');
    }
    $d = $store($sales);
    $tip = collect($d['tips'])->first(fn($t) => str_starts_with($t['id'], 'soldout:'));
    check('refused twice because it is finished: "mark it sold out?"', $tip && str_contains($tip['text'], 'Jollof was missing in 2 orders'), $d['tips']);
    $a = $tip['actions'][0] ?? ['url' => '/partner', 'body' => []];
    $path = parse_url($a['url'], PHP_URL_PATH);
    [$code] = admin('POST', substr($path, strpos($path, '/partner')), (array)$a['body'], $sales);
    check('one tap, and it is; the tip goes away', $code < 400 && !collect($store($sales)['tips'])->contains(fn($t) => str_starts_with($t['id'], 'soldout:')), $code);
    $d = $office($boss);
    check('orders nobody answered: the restaurant and E-Ride are told', collect($store($papaOwner)['tips'])->contains(fn($t) => str_contains($t['text'], 'Nobody answered 2 orders')) && collect($d['tips'])->contains(fn($t) => str_contains($t['text'], 'Papa Grill did not answer 2 orders')), $d['tips']);
    $papa->forceFill(['is_open' => 0])->save();
    $tip = collect($store($papaOwner)['tips'])->first(fn($t) => str_starts_with($t['id'], 'closed:'));
    check('closed in opening hours: said, with a button', $tip && $tip['actions'][0]['label'] === 'Open now', $tip);
    check('trips piling up in one place: said to the admin', collect($d['tips'])->contains(fn($t) => str_contains($t['text'], 'wait for a driver at the same time')), $d['tips']);

    /* ---------------------------------------------------------------- 7. the pages, the board and the switches */
    $clean();
    [$code, $page] = admin('GET', '/partner/menu', [], $mamaOwner);
    check('the button is on the restaurant\'s pages', $code === 200 && str_contains($page, 'data-sa>') && str_contains($page, '"board":false'), $code);
    [$code, $page] = admin('GET', '/partner', [], $mamaOwner);
    check('on the orders board it uses the board\'s own answer', $code === 200 && str_contains($page, '"board":true'), $code);
    $clean();
    [, $page] = admin('GET', '/partner/orders/feed?av=', [], $mamaOwner);
    $feed = json_decode($page, true);
    check('which carries it', isset($feed['activity']['groups']) && count($feed['orders']) > 0, substr($page, 0, 300));
    [, $page] = admin('GET', '/partner/orders/feed', [], $mamaOwner);
    check('and an old page open since yesterday still works', array_key_exists('activity', $j = json_decode($page, true)) && $j['activity'] === null);
    $clean();
    [$code, $page] = admin('GET', '/admin/activity-settings', [], $boss);
    check('its settings page, and the bell no longer asks for itself', $code === 200 && str_contains($page, 'Where it shows') && str_contains($page, 'data-sa>') && !str_contains($page, 'setInterval(getNotifications'), $code);
    try {
        [$code] = admin('GET', '/admin/activity-settings', [], $inBamenda);
    } catch (Throwable $e) {
        $code = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500;
    }
    AdminCity::stop();
    check('not for a city manager', $code === 403, $code);
    admin('POST', '/admin/activity-settings', ['panels' => ['admin' => 1], 'claim_minutes' => 10], $boss);
    check('switched off for restaurants', \App\StaffActivity\Settings::on('admin') && !\App\StaffActivity\Settings::on('store') && \App\StaffActivity\Settings::claimMinutes() === 10);
    $d = $store($mamaOwner);
    check('open pages put it away', ($d['off'] ?? null) === true, $d);
    [, $page] = admin('GET', '/partner/menu', [], $mamaOwner);
    check('and new ones do not show it', !str_contains($page, 'data-sa>'));
    $set('activity_admin', 0, \App\StaffActivity\Settings::TYPE);
    $clean();
    [, $page] = admin('GET', '/admin/activity-settings', [], $boss);
    check('off for the admin: the bell asks for itself again', !str_contains($page, 'data-sa>') && str_contains($page, 'setInterval(getNotifications'));
    [$code] = admin('GET', '/partner/activity');
    check('nobody signed in: nothing', $code !== 200, $code);

    /* ---------------------------------------------------------------- 8. the order of importance */
    $line = fn(array $m) => Line::make('x', 1, 'now', $m + ['title' => 'x']);
    check('less time left is first', Line::score($line(['by' => now()->addMinutes(2)])) > Line::score($line(['by' => now()->addMinutes(60)])));
    check('waiting longer is first', Line::score($line(['since' => now()->subHours(2)])) > Line::score($line(['since' => now()->subMinutes(5)])));
    check('more money is first, but never before what is urgent', Line::score($line(['money' => 50000])) > Line::score($line(['money' => 500])) && Line::score($line(['money' => 900000, 'weight' => 4])) < Line::score($line(['weight' => 5])));
});
