<?php
/*
 * Ask E-Ride inside the activity button: the ready questions of each panel and role answered from E-Ride's
 * numbers, own words through the AI (a stand-in here), what the AI is given (no name, no phone, nothing the
 * person may not see), limits, and what happens when the AI rests. Rolled back.
 *   php tests/Activity/ask_eride_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing';

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\AdminModule\Lib\BusinessPulse;
use Modules\AssistantManagement\Entities\AssistantQuestion;
use Modules\AssistantManagement\Lib\AssistantSettings;
use Modules\AssistantManagement\Lib\Providers\ChatProvider;
use Modules\AssistantManagement\Lib\Providers\ProviderUnavailable;
use Modules\AssistantManagement\Service\AssistantService;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusBooking;
use Modules\BusManagement\Entities\BusCompanyStaff;
use Modules\BusManagement\Entities\BusCompanyStatement;
use Modules\BusManagement\Entities\BusDeparture;
use Modules\BusManagement\Entities\BusDestination;
use Modules\BusManagement\Entities\BusStaff;
use Modules\BusManagement\Entities\BusStatement;
use Modules\BusManagement\Entities\BusTicket;
use Modules\BusManagement\Entities\BusVehicle;
use Modules\BusManagement\Service\CompanyService;
use Modules\HotelManagement\Entities\HotelRoom;
use Modules\HotelManagement\Entities\HotelRoomType;
use Modules\HotelManagement\Entities\HotelStaff;
use Modules\HotelManagement\Service\InquiryService;
use Modules\HotelManagement\Service\PartnerService;
use Modules\PlaceManagement\Entities\Place;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreItem;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreStaff;
use Modules\StoreManagement\Entities\StoreStatement;
use Modules\StoreManagement\Lib\StoreTeam;
use Modules\UserManagement\Entities\Role;
use Modules\UserManagement\Entities\User;
use Modules\ZoneManagement\Lib\AdminCity;

class FakeAi implements ChatProvider
{
    public array $asked = [];
    public ?array $answer = ['reply' => 'Fine.', 'answered' => true];

    public function complete(string $system, string $user, string $key, string $model): string
    {
        $this->asked[] = ['system' => $system, 'user' => $user];
        if ($this->answer === null) {
            $e = new ProviderUnavailable('busy', 1);
            throw $e;
        }
        return json_encode($this->answer);
    }

    public function last(): string
    {
        return $this->asked ? end($this->asked)['system'] : '';
    }
}

run(function () {
    Http::fake(fn() => Http::response(['access_token' => 't', 'expires_in' => 3600], 200));
    $manager = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::connection()->getName()]);
    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
    $manager->begin(DB::connection()->getName(), 1);
    onlyTestZones();
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    DB::table('business_settings')->whereIn('settings_type', [\App\StaffActivity\Settings::TYPE, AssistantSettings::TYPE, 'bus_settings', 'hotel_settings'])->delete();
    $set = function (string $key, $value, string $type) {
        DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => $type])->delete();
        DB::table('business_settings')->insert(['id' => (string)Str::uuid(), 'key_name' => $key, 'settings_type' => $type, 'value' => json_encode((string)$value), 'created_at' => now(), 'updated_at' => now()]);
        \App\Lib\BusinessSettingCache::flush();
    };
    $set('assistant_enabled', 1, AssistantSettings::TYPE);
    $set('assistant_gemini_key', AssistantSettings::encrypt('test-key'), AssistantSettings::TYPE);
    \App\Lib\BusinessSettingCache::flush();
    DB::table('assistant_questions')->where('audience', 'staff')->delete();
    $ai = new FakeAi;
    app()->bind(AssistantService::class, function () use ($ai) {
        $s = new AssistantService;
        $s->useClient('gemini', $ai);
        $s->useClient('grok', $ai);
        return $s;
    });
    Carbon::setTestNow(today()->setTime(10, 0));

    $clean = function () {
        Cache::flush();
        (new ReflectionProperty(BusinessPulse::class, 'memo'))->setValue(null, []);
        AdminCity::stop();
    };
    $call = function (string $method, string $uri, array $data, $who) use ($clean) {
        $clean();
        [$code, $body] = admin($method, $uri, $data, $who, true);
        AdminCity::stop();
        return ['code' => $code] + (json_decode($body, true) ?? []);
    };
    $offer = fn($uri, $who) => $call('GET', $uri, [], $who);
    $quick = fn($uri, $who, $id) => $call('POST', $uri, ['quick' => $id], $who);
    $words = fn($uri, $who, $q, $before = null) => $call('POST', $uri, array_filter(['question' => $q, 'before' => $before]), $who);
    $ids = fn($o) => array_column($o['quick'] ?? [], 'id');

    /* ---------------------------------------------------------------- 1. a restaurant */
    $U = '/partner/activity/ask';
    $owner = person('Bih', PARTNER_USER_TYPE);
    Store::create(['user_id' => $owner->id, 'name' => 'Mama Achu', 'type' => 'restaurant', 'phone' => '677000001', 'address' => 'Commercial Avenue', 'latitude' => 5.96, 'longitude' => 10.15, 'zone_id' => $zone->id, 'is_active' => 1, 'is_open' => 1, 'default_prep_minutes' => 25, 'slug' => 'ask-' . Str::lower(Str::random(6))]);
    $store = Store::where('user_id', $owner->id)->first();
    $mary = person('Mary', PARTNER_USER_TYPE);
    StoreStaff::create(['store_id' => $store->id, 'user_id' => $mary->id, 'role' => 'sales', 'permissions' => StoreTeam::ROLES['sales'], 'status' => 'active']);
    $eats = person('Zxqwin', 'customer', ['last_name' => 'Marieplo', 'fcm_token' => 'tok', 'current_language_key' => 'en']);
    $item = StoreItem::create(['store_id' => $store->id, 'name' => 'Achu', 'price' => 3000, 'is_available' => 1])->fresh();
    $order = function (string $status, array $more = [], int $n = 1) use ($eats, $store, $zone, $item) {
        $o = StoreOrder::create($more + ['customer_id' => $eats->id, 'store_id' => $store->id, 'zone_id' => $zone->id, 'status' => $status, 'fulfilment' => 'pickup', 'items_subtotal' => 3000 * $n, 'delivery_fee' => 0, 'total' => 3000 * $n,
            'payment_method' => 'fapshi', 'payment_status' => 'paid', 'paid_to' => 'eride', 'drop_address' => 'Secret street 9', 'drop_latitude' => 5.95, 'drop_longitude' => 10.16, 'receiver_name' => 'Zxqwin', 'receiver_phone' => $eats->phone, 'placed_at' => now(), 'arrive_at' => now()->addHour()]);
        $o->items()->create(['store_item_id' => $item->id, 'name' => 'Achu', 'unit_price' => 3000, 'quantity' => $n, 'line_total' => 3000 * $n]);
        return $o->fresh();
    };
    $late = $order('accepted', ['paid_at' => now()->subMinutes(30), 'accepted_at' => now()->subMinutes(31), 'ready_at' => now()->subMinutes(5), 'prep_minutes' => 25]);
    $order('delivered', ['delivered_at' => now()->subHour(), 'placed_at' => now()->subHours(2)], 4);
    $order('delivered', ['delivered_at' => now()->subDays(9), 'placed_at' => now()->subDays(9)], 2);
    StoreStatement::forceCreate(['store_id' => $store->id, 'period_from' => today()->subDays(14), 'period_to' => today()->subDays(7), 'amount' => 4500, 'status' => StoreStatement::DUE, 'due_at' => now()->addDays(3)]);

    $o = $offer($U, $owner);
    check('the owner can ask everything, in own words too', $o['code'] === 200 && $ids($o) === ['late', 'today', 'week', 'best', 'sold_out', 'owed'] && $o['free'] === true, $o);
    $s = $offer($U, $mary);
    check('a cashier cannot ask about the money', $ids($s) === ['late', 'today', 'sold_out'], $s);
    check('nor get it by asking anyway', $quick($U, $mary, 'owed')['code'] === 403 && $quick($U, $mary, 'week')['code'] === 403);
    $r = $quick($U, $mary, 'late');
    check('which orders are late: the one, and by how much', $r['code'] === 200 && str_contains($r['reply'], '#' . $late->ref_id) && str_contains($r['reply'], '5') && $r['pages'][0]['url'] !== '', $r);
    check('today, with the money for the owner only', str_contains($quick($U, $owner, 'today')['reply'], '12,000') && !str_contains($quick($U, $mary, 'today')['reply'], '12,000'));
    $r = $quick($U, $owner, 'week');
    check('this week against the last', str_contains($r['reply'], '12,000') && str_contains($r['reply'], '6,000'), $r);
    check('what sells best', str_contains($quick($U, $owner, 'best')['reply'], 'Achu (6)'));
    check('what is owed, and when', str_contains($quick($U, $owner, 'owed')['reply'], '4,500') && $ai->asked === [], $quick($U, $owner, 'owed'));
    check('none of this used the AI or was counted', AssistantQuestion::where('audience', 'staff')->count() === 0);

    $ai->answer = ['reply' => 'Order #' . $late->ref_id . ' (L1) is late. **Tell** the kitchen.', 'answered' => true, 'lines' => ['L1', 'L99'], 'pages' => ['P1', 'P77']];
    $r = $words($U, $owner, 'What is wrong now? Call me on 677 12 34 56 78');
    check('own words: the answer, the line under it and the page', $r['ok'] === true && !str_contains($r['reply'], 'L1') && $r['lines'] === ['order_cooking:' . $late->id] && count($r['pages']) === 1, $r);
    $p = $ai->last();
    check('the AI has the lines, the numbers and the pages', str_contains($p, 'should be ready') && str_contains($p, '4,500') && str_contains($p, 'opening hours'));
    check('and no name, phone or address of the customer', !str_contains($p, 'Zxqwin') && !str_contains($p, 'Marieplo') && !str_contains($p, 'Secret street') && !str_contains($p, substr($eats->phone, -8)) && !str_contains(end($ai->asked)['user'], '677 12'), end($ai->asked)['user']);
    $words($U, $mary, 'How much money do we owe?');
    $p = $ai->last();
    check('for the cashier the AI does not know the money either', !str_contains($p, '4,500') && !str_contains($p, '6,000') && !str_contains($p, 'statements') && !str_contains($p, 'add staff'));
    $words($U, $owner, 'And yesterday?', ['q' => 'How is today going?', 'a' => 'One order.']);
    check('the question before is remembered', str_contains($ai->last(), 'They asked: How is today going?'));
    $q = AssistantQuestion::where('audience', 'staff')->latest('created_at')->first();
    check('kept for the admin, by panel', $q && $q->screen === 'store' && $q->status === 'answered' && AssistantQuestion::where('audience', 'staff')->count() === 3);
    $ai->answer = null;
    $r = $words($U, $owner, 'Are you there?');
    check('the AI rests: said plainly, nothing breaks, and it does not count', $r['code'] === 200 && $r['ok'] === false && str_contains($r['reply'], 'resting') && AssistantQuestion::where('audience', 'staff')->where('status', 'answered')->count() === 3, $r);
    $ai->answer = ['reply' => 'Yes.', 'answered' => false];
    \App\StaffActivity\Settings::saveAsk(true, 3, 200);
    $words($U, $owner, 'One more');
    $n = count($ai->asked);
    $r = $words($U, $owner, 'And one more');
    check('the daily number of a person', $r['ok'] === false && str_contains($r['reply'], '3') && count($ai->asked) === $n && $words($U, $mary, 'Me too')['ok'] === true, $r);
    \App\StaffActivity\Settings::saveAsk(true, 50, 5);
    check('and of all teams together', $words($U, $owner, 'Again')['ok'] === false);
    \App\StaffActivity\Settings::saveAsk(false, 50, 500);
    check('own words switched off: the ready questions stay', $offer($U, $owner)['free'] === false && $words($U, $owner, 'Hello')['ok'] === false && $quick($U, $owner, 'late')['ok'] === true);
    \App\StaffActivity\Settings::saveAsk(true, 50, 500);
    $set('assistant_enabled', 0, AssistantSettings::TYPE);
    check('the assistant switched off: the same', $offer($U, $owner)['free'] === false);
    $set('assistant_enabled', 1, AssistantSettings::TYPE);
    check('an empty question is refused', $call('POST', $U, [], $owner)['code'] === 422 && $call('POST', $U, ['question' => str_repeat('a', 900)], $owner)['code'] === 422);

    /* ---------------------------------------------------------------- 2. a hotel */
    $U = '/partner/hotel/activity/ask';
    $place = Place::create(['name' => 'Hilltop', 'category' => 'hotel', 'explore_category' => 'stay', 'latitude' => 5.955, 'longitude' => 10.15, 'zone_id' => $zone->id, 'address' => 'Up Station', 'phone' => '677000002', 'is_active' => 1]);
    [$hotel] = app(PartnerService::class)->makePartner($place->fresh(), ['manager_name' => 'Boss', 'password' => 'secret-pass-1'], null);
    $boss = User::findOrFail(HotelStaff::where('hotel_id', $hotel->id)->value('user_id'));
    $type = HotelRoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'beds' => '1 double', 'max_guests' => 2, 'price_from' => 15000, 'photos' => ['a.jpg'], 'active' => true, 'sort' => 1]);
    foreach (['1', '2', '3'] as $no) {
        HotelRoom::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => $no, 'state' => $no === '3' ? 'to_clean' : 'ready', 'active' => true]);
    }
    app(PartnerService::class)->refreshStatus($hotel);
    [$row] = app(PartnerService::class)->addStaff($hotel->fresh(), ['name' => 'Rec', 'role' => HotelStaff::RECEPTION, 'password' => 'secret-pass-1']);
    $rec = User::findOrFail($row->user_id);
    app(InquiryService::class)->ask($eats, $hotel->fresh(), ['room_type_id' => $type->id, 'check_in' => today()->toDateString(), 'check_out' => today()->addDay()->toDateString(), 'guests' => 2, 'rooms' => 1, 'question' => 'My number is 699887766']);
    $o = $offer($U, $rec);
    check('a hotel\'s questions', $o['code'] === 200 && $ids($o) === ['free', 'today', 'answers', 'week'], $o);
    $r = $quick($U, $rec, 'free');
    check('free tonight, by type, and what to clean', str_contains($r['reply'], 'Standard: 3') && str_contains($r['reply'], '1'), $r);
    check('the others answer too', collect(['today', 'answers', 'week'])->every(fn($i) => $quick($U, $boss, $i)['ok'] === true && !str_contains($quick($U, $boss, $i)['reply'], 'could not')));
    $ai->answer = ['reply' => 'A guest waits.', 'lines' => ['L1']];
    $r = $words($U, $rec, 'Who waits?');
    $p = $ai->last();
    check('the guest is described, not named; what they wrote stays here', str_starts_with($r['lines'][0] ?? '', 'guest_asks:') && str_contains($p, 'a guest asks about a room') && !str_contains($p, 'Zxqwin') && !str_contains($p, '699887766') && !str_contains($p, 'room types, photos'), $p);
    check('the manager\'s AI knows the setup page', $words($U, $boss, 'How do I add a room?')['ok'] && str_contains($ai->last(), 'room types, photos'));

    /* ---------------------------------------------------------------- 3. a bus agency and its head office */
    $agency = fn($city) => BusAgency::create(['name' => 'Test ' . $city, 'slug' => 'test-' . Str::lower(Str::random(8)), 'google_place_id' => 'x' . Str::random(12), 'origin_city' => $city, 'lat' => 5.96, 'lng' => 10.15, 'phone' => '677000003', 'status' => BusAgency::LIVE,
        'fapshi_ok_at' => now(), 'webhook_code' => Str::lower(Str::random(12)), 'rules' => ['id_check' => 'number', 'paper_copy' => false], 'commission_app_pct' => 5, 'commission_counter_pct' => 2])->fresh();
    [$bam, $dla] = [$agency('Bamenda'), $agency('Douala')];
    $worker = function ($name, $a, $role) {
        $u = person($name, PARTNER_USER_TYPE);
        BusStaff::create(['agency_id' => $a->id, 'user_id' => $u->id, 'role' => $role, 'active' => true]);
        return $u;
    };
    [$bm, $bd, $bg, $ba] = [$worker('M', $bam, BusStaff::MANAGER), $worker('D', $bam, BusStaff::COUNTER), $worker('G', $bam, BusStaff::BOARDING), $worker('A', $bam, BusStaff::ACCOUNTANT)];
    $veh = BusVehicle::create(['agency_id' => $bam->id, 'registration' => 'NW 1', 'class' => 'vip', 'status' => 'active', 'total_seats' => 30, 'seats_per_row' => 4, 'aisle_position' => 2]);
    $dest = BusDestination::create(['agency_id' => $bam->id, 'city' => 'Yaoundé', 'duration_minutes' => 360, 'active' => true]);
    $dep = BusDeparture::create(['agency_id' => $bam->id, 'destination_id' => $dest->id, 'class' => 'vip', 'kind' => 'regular', 'date' => today()->toDateString(), 'time' => '13:00', 'vehicle_id' => $veh->id, 'seat_plan' => ['seats' => array_map('strval', range(1, 30))], 'capacity' => 30, 'status' => BusDeparture::SCHEDULED])->fresh();
    $book = function ($status, $seats, $more = [], $t = BusTicket::HELD) use ($bam, $dep, $eats) {
        $b = BusBooking::create($more + ['code' => Str::upper(Str::random(8)), 'agency_id' => $bam->id, 'departure_id' => $dep->id, 'customer_id' => $eats->id, 'source' => BusBooking::APP, 'status' => $status, 'amount' => 6000 * $seats, 'phone' => $eats->phone, 'respond_by' => now()->addMinutes(8)]);
        for ($i = 0; $i < $seats; $i++) {
            BusTicket::create(['code' => Str::upper(Str::random(8)), 'booking_id' => $b->id, 'departure_id' => $dep->id, 'seat' => (string)random_int(1, 30), 'passenger_name' => 'Zxqwin', 'fare' => 6000, 'status' => $t]);
        }
    };
    $book(BusBooking::PAID, 3, ['paid_at' => now()], BusTicket::VALID);
    $book(BusBooking::REQUESTED, 1);
    BusStatement::create(['agency_id' => $bam->id, 'month' => today()->subMonth()->startOfMonth()->toDateString(), 'app_tickets' => 1, 'app_fares' => 6000, 'app_commission' => 700, 'counter_tickets' => 0, 'counter_fares' => 0, 'counter_commission' => 0, 'total' => 700, 'due_on' => today()->addDays(5)->toDateString(), 'status' => 'due']);
    $U = '/partner/bus-agency/activity/ask';
    check('each role of an agency has its own questions', $ids($offer($U, $bm)) === ['next', 'today', 'taken', 'week', 'owed'] && $ids($offer($U, $bd)) === ['next', 'today'] && $ids($offer($U, $bg)) === ['next'] && $ids($offer($U, $ba)) === ['next', 'taken', 'week'], [$ids($offer($U, $bm)), $ids($offer($U, $ba))]);
    $r = $quick($U, $bg, 'next');
    check('the next bus and its seats', str_contains($r['reply'], '13:00') && str_contains($r['reply'], '4 of 30'), $r);
    check('taken today, owed to E-Ride', str_contains($quick($U, $ba, 'taken')['reply'], '18,000') && str_contains($quick($U, $bm, 'owed')['reply'], '700') && $quick($U, $bd, 'taken')['code'] === 403, $quick($U, $bm, 'owed'));
    check('today at the counter', str_contains($quick($U, $bd, 'today')['reply'], '3') && $quick($U, $bm, 'week')['ok'] === true);
    $words($U, $bd, 'What now?');
    $p = $ai->last();
    check('the counter\'s AI: the request without the passenger, no takings', str_contains($p, 'a passenger asks for seats') && !str_contains($p, 'Zxqwin') && !str_contains($p, '18,000') && !str_contains($p, 'Fapshi, statements'), $p);

    $company = app(CompanyService::class)->create(['name' => 'Test Express']);
    $bam->update(['company_id' => $company->id]);
    $dla->update(['company_id' => $company->id, 'online_paused_at' => now()]);
    $head = function ($name, $role, $only = null) use ($company) {
        $u = person($name, PARTNER_USER_TYPE);
        BusCompanyStaff::create(['company_id' => $company->id, 'user_id' => $u->id, 'role' => $role, 'agency_ids' => $only, 'active' => true]);
        return $u;
    };
    [$dir, $reg] = [$head('Dir', BusCompanyStaff::DIRECTOR), $head('Reg', BusCompanyStaff::REGIONAL, [(string)$dla->id])];
    BusCompanyStatement::create(['company_id' => $company->id, 'month' => today()->subMonth()->startOfMonth()->toDateString(), 'total' => 9900, 'due_on' => today()->addDays(5)->toDateString(), 'status' => 'due']);
    $U = '/partner/bus-company/activity/ask';
    check('the head office, and a regional manager without the money', $ids($offer($U, $dir)) === ['today', 'branches', 'answers', 'taken', 'owed'] && $ids($offer($U, $reg)) === ['today', 'branches', 'answers']);
    check('its answers name the branches', str_contains($quick($U, $dir, 'today')['reply'], 'Douala') && str_contains($quick($U, $dir, 'branches')['reply'], 'Bamenda 10%') && str_contains($quick($U, $dir, 'taken')['reply'], '18,000') && str_contains($quick($U, $dir, 'owed')['reply'], '9,900') && str_contains($quick($U, $dir, 'answers')['reply'], 'Bamenda'), $quick($U, $dir, 'branches'));
    check('a regional manager hears nothing of the other branches', !str_contains($quick($U, $reg, 'answers')['reply'], 'Bamenda') && !str_contains($quick($U, $reg, 'today')['reply'], '3 of'));
    $words($U, $reg, 'How much did Bamenda take?');
    check('and neither does their AI', !str_contains($ai->last(), 'Bamenda') && !str_contains($ai->last(), '9,900'), $ai->last());

    /* ---------------------------------------------------------------- 4. the admin */
    $U = '/admin/activity/ask';
    $office = person('Head Office', 'super-admin');
    Illuminate\Support\Facades\Auth::guard('web')->setUser($office);
    $role = Role::create(['name' => 'Food ' . uniqid(), 'modules' => ['store_management'], 'is_active' => 1]);
    $food = person('Food desk', 'admin-employee');
    $food->forceFill(['role_id' => $role->id])->save();
    $food->moduleAccess()->create(['role_id' => $role->id, 'module_name' => 'store_management', 'view' => 1, 'add' => 1, 'update' => 1, 'delete' => 1, 'log' => 1, 'export' => 1]);
    $o = $offer($U, $office);
    check('the office can ask about everything', $ids($o) === ['needs', 'rides', 'week', 'earned', 'food', 'owing'], $o);
    check('the food desk only about its part', $ids($offer($U, $food->fresh())) === ['needs', 'week', 'food', 'owing'] && $quick($U, $food->fresh(), 'earned')['code'] === 403, $ids($offer($U, $food->fresh())));
    $all = collect($ids($o))->mapWithKeys(fn($i) => [$i => $quick($U, $office, $i)['reply'] ?? null]);
    check('every answer is there', $all->every(fn($t) => is_string($t) && $t !== '' && !str_contains($t, 'could not be read')), $all);
    check('who owes E-Ride', str_contains($all['owing'], 'Mama Achu') && str_contains($all['owing'], '4,500'), $all['owing']);
    $r = $words($U, $food->fresh(), 'How many drivers are online?');
    $p = $ai->last();
    check('the food desk\'s AI has no rides and no pages it may not open', $r['ok'] && !str_contains($p, 'drivers online,') && !str_contains($p, 'Heat map') && str_contains($p, 'Food'), $p);
    check('a partner cannot ask the office', !in_array($call('POST', $U, ['quick' => 'needs'], $owner)['code'], [200], true));
    [$code, $page] = admin('GET', '/admin/activity-settings', [], $office);
    check('the settings show it', $code === 200 && str_contains($page, 'ask_person'));
    admin('POST', '/admin/activity-settings', ['panels' => ['admin' => 1], 'claim_minutes' => 10, 'ask_person' => 7, 'ask_day' => 90], $office);
    check('and save it', \App\StaffActivity\Settings::ask() === ['on' => false, 'person' => 7, 'day' => 90], \App\StaffActivity\Settings::ask());
    check('a panel switched off cannot be asked', $quick('/partner/activity/ask', $owner, 'late')['code'] === 404);

    /* ---------------------------------------------------------------- 5. in French */
    \App\StaffActivity\Settings::save(['admin' => 1, 'store' => 1, 'hotel' => 1, 'bus' => 1, 'company' => 1], 15);
    $fr = include base_path('resources/lang/fr/lang.php');
    $missing = [];
    foreach (['Facts', 'Ask'] as $f) {
        preg_match_all("/translate\\((?:key: )?'((?:[^'\\\\]|\\\\.)*)'/", file_get_contents(app_path("StaffActivity/$f.php")), $m);
        foreach (array_unique($m[1]) as $t) {
            $k = removeSpecialCharacters(stripslashes($t));
            if (!isset($fr[$k]) || (str_contains($k, ' ') && $fr[$k] === $k)) {
                $missing[] = stripslashes($t);
            }
        }
    }
    check('every text has its French', $missing === [], $missing);
});
