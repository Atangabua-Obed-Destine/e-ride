<?php
/*
 * Food & Shops money: partners hold their customers' money in their own Fapshi, refunds are required, and
 * E-Ride follows who has how much. Through the real app, portal and admin requests, with Fapshi pretended.
 * Rolled back.
 *   php tests/Stores/food_money_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Modules\StoreManagement\Transformers\StorePresenter;
use Modules\Gateways\Services\FapshiClient;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\AdminModule\Lib\BusinessPulse;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreAdjustment;
use Modules\StoreManagement\Entities\StoreItem;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StorePayment;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Entities\StoreStatement;
use Modules\StoreManagement\Lib\StoreMoney;
use Modules\StoreManagement\Lib\StoreSettings;
use Modules\StoreManagement\Service\StoreOrderService;
use Modules\StoreManagement\Service\StorePaymentService;
use Modules\StoreManagement\Service\StoreRefundService;
use Modules\StoreManagement\Service\StoreStatementService;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\UserAccount;

run(function () {
    // What waits for the money to be saved (the messages) runs when E-Ride's own transaction ends, not the test's.
    $manager = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::connection()->getName()]);
    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
    $manager->begin(DB::connection()->getName(), 1);
    Storage::fake('papers');

    // Fapshi, pretended: every link has a number, and is paid when the test says so.
    $fapshi = [];
    Http::fake(function ($request) use (&$fapshi) {
        $url = $request->url();
        if (str_contains($url, '/initiate-pay')) {
            $id = 'TX' . strtoupper(Str::random(8));
            $fapshi[$id] = ['transId' => $id, 'status' => 'CREATED', 'amount' => $request['amount'], 'externalId' => $request['externalId'] ?? ''];
            return Http::response(['link' => 'https://checkout.test/' . $id, 'transId' => $id, 'message' => 'ok'], 200);
        }
        if (preg_match('#/payment-status/([^/?]+)#', $url, $m)) {
            return isset($fapshi[$m[1]]) ? Http::response($fapshi[$m[1]], 200) : Http::response(['message' => 'not found'], 404);
        }
        if (str_contains($url, '/balance')) {
            return Http::response(['balance' => 1000], 200);
        }
        return Http::response(['access_token' => 't', 'expires_in' => 3600], 200);
    });
    onlyTestZones();
    $set = function (string $key, $value, string $type = STORE_SETTINGS) {
        DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => $type])->delete();
        DB::table('business_settings')->insert(['id' => (string)Str::uuid(), 'key_name' => $key, 'settings_type' => $type, 'value' => json_encode((string)$value), 'created_at' => now(), 'updated_at' => now()]);
        \App\Lib\BusinessSettingCache::flush();
        Illuminate\Support\Facades\Cache::flush();
    };
    DB::table('business_settings')->where('settings_type', STORE_SETTINGS)->where('key_name', '!=', 'store_order_parcel_category_id')->delete();
    $set('store_ordering_status', 1);
    DB::table('settings')->where(['key_name' => 'fapshi', 'settings_type' => 'payment_config'])->update(['is_active' => 1]);
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    $boss = \Modules\UserManagement\Entities\User::where('user_type', 'super-admin')->first() ?? person('Head Office', 'super-admin');
    $eats = person('Ngwe', 'customer', ['fcm_token' => 'tok-ngwe', 'current_language_key' => 'en']);

    $makeStore = function (string $name, bool $own = true) use ($zone) {
        $owner = person($name . ' owner', PARTNER_USER_TYPE);
        Store::create(['user_id' => $owner->id, 'name' => $name, 'type' => 'restaurant', 'phone' => '677000001', 'address' => 'Commercial Avenue', 'latitude' => 5.96, 'longitude' => 10.15,
            'zone_id' => $zone->id, 'is_active' => 1, 'is_open' => 1, 'slug' => Str::slug($name) . '-' . Str::lower(Str::random(5))]);
        $store = Store::where('user_id', $owner->id)->first();
        if ($own) {
            $store->forceFill(['fapshi' => ['api_user' => 'u', 'api_key' => 'FAK_TEST_x', 'webhook_secret' => 's', 'mode' => 'test'], 'fapshi_ok_at' => now(), 'own_payments' => 1, 'fapshi_code' => Str::lower(Str::random(16))])->save();
        }
        $items = collect([['Achu', 3000], ['Fufu corn', 1500]])->map(function ($i) use ($store) {
            StoreItem::create(['store_id' => $store->id, 'name' => $i[0], 'price' => $i[1], 'is_available' => 1]);
            return StoreItem::where('store_id', $store->id)->where('name', $i[0])->first(); // read back: the model made has no usable id
        });
        return [$store->fresh(), $owner, $items];
    };
    [$mama, $mamaOwner, $dishes] = $makeStore('Mama Achu');
    [$papa, $papaOwner, $papaDishes] = $makeStore('Papa Grill', false);

    $driver = driverAt('Rider', 5.961, 10.151);
    UserAccount::where('user_id', $driver->id)->update(['payable_balance' => 0, 'receivable_balance' => 0]);
    /** A paid order in a state, as if it had come this far: delivery by a rider unless told otherwise. */
    $order = function (Store $store, array $more = [], ?array $lines = null, bool $rider = true) use ($eats, $zone, $driver, $dishes, $papaDishes) {
        $menu = $store->name === 'Mama Achu' ? $dishes : $papaDishes;
        $lines ??= [[$menu[0], 1], [$menu[1], 2]];
        $food = array_sum(array_map(fn($l) => $l[0]->price * $l[1], $lines));
        $fee = $rider ? 800 : 0;
        $trip = null;
        if ($rider) {
            $trip = new TripRequest;
            $trip->forceFill(['customer_id' => $eats->id, 'driver_id' => $driver->id, 'zone_id' => $zone->id, 'type' => 'parcel', 'current_status' => $more['trip'] ?? COMPLETED, 'payment_method' => 'fapshi', 'estimated_fare' => $fee, 'actual_fare' => $fee,
                'estimated_distance' => 2, 'entrance' => null])->save();
            $trip = TripRequest::latest('created_at')->where('driver_id', $driver->id)->orderByDesc('ref_id')->first();
            DB::table('transactions')->insert(['id' => (string)Str::uuid(), 'attribute' => 'driver_earning', 'attribute_id' => $trip->id, 'credit' => 640, 'debit' => 0, 'balance' => 640, 'user_id' => $driver->id, 'account' => 'receivable_balance', 'created_at' => now(), 'updated_at' => now()]);
        }
        unset($more['trip']);
        $shop = $store->takesOwnPayments();
        $o = StoreOrder::create($more + ['customer_id' => $eats->id, 'store_id' => $store->id, 'zone_id' => $zone->id, 'status' => StoreOrder::DELIVERED, 'fulfilment' => $rider ? 'delivery' : 'pickup', 'delivered_by' => 'rider',
            'items_subtotal' => $food, 'delivery_fee' => $fee, 'rider_fee' => $rider ? $fee : null, 'total' => $food + $fee, 'payment_method' => $shop ? 'mobile_money' : 'fapshi', 'payment_status' => 'paid', 'paid_to' => $shop ? 'shop' : 'eride', 'paid_at' => now()->subHours(2),
            'drop_address' => 'Up Station', 'drop_latitude' => 5.95, 'drop_longitude' => 10.16, 'receiver_name' => 'Ngwe', 'receiver_phone' => $eats->phone, 'placed_at' => now()->subHours(2), 'accepted_at' => now()->subHours(2), 'prep_minutes' => 20,
            'ready_at' => now()->subMinutes(100), 'commission_pct' => StoreMoney::commissionPercent($store), 'trip_request_id' => $trip?->id]);
        foreach ($lines as [$dish, $n]) {
            $o->items()->create(['store_item_id' => $dish->id, 'name' => $dish->name, 'unit_price' => $dish->price, 'quantity' => $n, 'line_total' => $dish->price * $n]);
        }
        $o = StoreOrder::find($o->id);
        if (in_array($o->status, [StoreOrder::DELIVERED], true)) {
            $o->delivered_at = $o->delivered_at ?? now()->subHour();
            $o->settled_at = now()->subHour();
            StoreMoney::split($o);
            $o->save();
        }
        return $o->fresh();
    };
    $seen = 0;
    $told = function () use ($eats, &$seen) {
        app()->terminate();
        $rows = DB::table('app_notifications')->where('user_id', $eats->id)->where('id', '>', $seen)->orderBy('id')->get(['id', 'title', 'description']);
        $seen = max($seen, (int)$rows->max('id'));
        return $rows->map(fn($r) => $r->title . ' | ' . $r->description)->implode(' // ');
    };
    $parts = fn(StoreOrder $o) => array_map('floatval', [$o->fresh()->partner_earning, $o->fresh()->driver_part, $o->fresh()->eride_part, $o->fresh()->owed_to_eride]);
    $todo = function (string $key) {
        Illuminate\Support\Facades\Cache::flush();
        (new ReflectionProperty(BusinessPulse::class, 'memo'))->setValue(null, []);
        return BusinessPulse::attentionCount($key);
    };
    $ask = fn(StoreOrder $o, array $data) => api('POST', "/api/customer/store-orders/{$o->id}/refund", $data, $eats);
    $refund = fn(StoreOrder $o) => StoreRefund::where('store_order_id', $o->id)->latest()->orderByDesc('id')->first();
    $service = app(StoreRefundService::class);

    /* ---------------------------------------------------------------- 1. an order from start to end, paid to the store */
    [$code, $b] = api('POST', '/api/customer/store-orders/quote', ['store_id' => $mama->id, 'fulfilment' => 'pickup', 'arrive_at' => now()->addHour()->toIso8601String(), 'items' => [['item_id' => $dishes[0]->id, 'quantity' => 1]]], $eats);
    check('the basket says the Mobile Money fee before ordering', $code === 200 && ($b['data']['mobile_money_fee'] ?? null) == 93 && $b['data']['mobile_money_fee_applies'] === true, $b);
    $set('store_commission_percent', 10);
    [$code, $b] = api('POST', '/api/customer/store-orders', ['store_id' => $mama->id, 'fulfilment' => 'pickup', 'arrive_at' => now()->addHour()->toIso8601String(), 'items' => [['item_id' => $dishes[0]->id, 'quantity' => 1]], 'payment_method' => 'fapshi'], $eats);
    $o = StoreOrder::find($b['data']['order']['id'] ?? '');
    check('ordered, with E-Ride\'s percentage of that day', $code === 200 && $o && $o->commission_pct === 10.0, $b);
    [$code, $body] = admin('POST', "/partner/orders/{$o->id}/accept", ['prep_minutes' => 15], $mamaOwner);
    check('the store confirms it', $code === 200 && $o->fresh()->status === StoreOrder::AWAITING_PAYMENT, $body);
    [$code, , $answer] = api('GET', "/api/customer/store-orders/{$o->id}/pay?payment_method=fapshi", [], $eats);
    $payment = StorePayment::where('store_order_id', $o->id)->first();
    check('the payment page is the store\'s own Fapshi, fee on top', $payment && $payment->amount === 3093 && $payment->fee === 93 && str_contains((string)$answer->headers->get('Location'), $payment->trans_id), [$code, $payment?->toArray()]);
    $fapshi[$payment->trans_id]['status'] = 'SUCCESSFUL';
    app(StorePaymentService::class)->sync($payment->fresh());
    $o->refresh();
    check('paid: the money is with the store', $o->payment_status === 'paid' && $o->paid_to === 'shop' && $o->pay_fee === 93.0 && $o->status === StoreOrder::ACCEPTED, $o->only(['status', 'payment_status', 'paid_to', 'pay_fee']));
    [, $page] = admin('GET', '/partner/orders/feed', [], $mamaOwner);
    $feed = json_decode($page, true);
    check('a store cannot stop a paid order, unless the setting says so', collect($feed['orders'])->firstWhere('id', $o->id)['can_cancel'] === false);
    $set('store_cancels_paid', 1);
    [, $page] = admin('GET', '/partner/orders/feed', [], $mamaOwner);
    $feed = json_decode($page, true);
    check('then it may, and the board says it must send the money', collect($feed['orders'])->firstWhere('id', $o->id)['can_cancel'] === true && collect($feed['orders'])->firstWhere('id', $o->id)['shop_paid'] === true && $feed['refunds'] === 0, $feed['refunds'] ?? $page);
    config(['app.url' => 'https://eride.test.cm']);
    check('a customer without an email: Fapshi gets ours, and does not ask', FapshiClient::receiptEmail() === 'no-reply@eride.test.cm', FapshiClient::receiptEmail());
    config(['app.url' => 'http://localhost']);
    check('no usable address: nothing is sent', FapshiClient::receiptEmail() === null);
    $short = [];
    foreach (range(100, 60000, 7) as $sum) {
        $gross = $sum + FapshiClient::feeOnTop($sum, 3);
        if ($gross * 0.97 < $sum - 0.001 || ($gross - 1) * 0.97 >= $sum) {
            $short[] = $sum;
        }
    }
    check('after Fapshi took its 3% the whole price is there, and not a franc too much is asked', $short === [], array_slice($short, 0, 5));
    check('no fee when the percentage is 0', FapshiClient::feeOnTop(3000, 0) === 0);
    app(StoreOrderService::class)->markReady($o);
    app(StoreOrderService::class)->handOver($o->fresh(), (string)$o->fresh()->collect_code);
    $o->refresh();
    check('collected: 10% is E-Ride\'s, the rest the store\'s', $o->status === StoreOrder::DELIVERED && $o->commission === 300.0 && $parts($o) === [2700.0, 0.0, 300.0, 300.0], $parts($o));

    /* ---------------------------------------------------------------- 2. the parts of a delivery by a rider */
    $d = $order($mama);
    check('of 6,800: store 5,400, driver 640, E-Ride 760; the store owes 1,400', $parts($d) === [5400.0, 640.0, 760.0, 1400.0], $parts($d));
    $e = $order($papa);
    check('paid to E-Ride: the same parts, and nothing owed', $parts($e) === [5400.0, 640.0, 760.0, 0.0] && $papa->balance() === 5400.0, [$parts($e), $papa->balance()]);

    /* ---------------------------------------------------------------- 3. asking */
    [$code, $b] = api('GET', "/api/customer/store-orders/{$d->id}", [], $eats);
    $r = $b['data']['refund'] ?? $b['data']['order']['refund'] ?? null;
    check('the order says it can be asked, until when, how much, and why', $code === 200 && $r['can_ask'] === true && $r['most'] == 6800 && count($r['reasons']) === 7 && $r['current'] === null && $r['photo'] === 'optional', $r ?? $b);
    $stranger = person('Stranger');
    [$code] = api('POST', "/api/customer/store-orders/{$d->id}/refund", ['reason' => 'missing'], $stranger);
    check('nobody else can ask for it', $code === 404, $code);
    [$code] = $ask($d, ['reason' => 'nonsense']);
    check('a reason from the list', $code !== 200 && !$refund($d), $code);
    [$code] = $ask($d, ['reason' => 'other']);
    check('"something else" needs words', $code !== 200 && !$refund($d), $code);
    $line = $d->items->firstWhere('name', 'Fufu corn');
    // With a photo, as the phone sends it: a form, lists as text.
    foreach (array_keys(config('auth.guards')) as $g) {
        Illuminate\Support\Facades\Auth::guard($g)->forgetUser();
    }
    app('auth')->forgetGuards();
    Laravel\Passport\Passport::actingAs($eats, [], 'api');
    $form = Illuminate\Http\Request::create("/api/customer/store-orders/{$d->id}/refund", 'POST', ['reason' => 'missing', 'comment' => 'One fufu was not in the bag', 'items' => json_encode([['id' => $line->id, 'quantity' => 1]])], [], ['photos' => [UploadedFile::fake()->image('bag.jpg', 60, 60)]], ['HTTP_ACCEPT' => 'application/json']);
    $res = app(Illuminate\Contracts\Http\Kernel::class)->handle($form);
    $b = json_decode($res->getContent(), true);
    $r = $refund($d);
    check('asked for one missing item, with a photo', $res->getStatusCode() === 200 && $r && $r->status === StoreRefund::ASKED && $r->asked_amount === 1500.0 && count($r->photos ?? []) === 1 && Storage::disk('papers')->exists('store/refund/' . $r->photos[0]), $b);
    [$code, $b] = $ask($d, ['reason' => 'missing', 'items' => [['id' => $line->id, 'quantity' => 1]]]);
    check('asked twice is asked once', $code === 200 && StoreRefund::where('store_order_id', $d->id)->count() === 1, $b);
    check('the store has 24 hours', abs($r->answer_by->diffInMinutes(now()->addHours(24))) < 2);
    [, $page] = admin('GET', '/partner/refunds', [], $mamaOwner);
    check('the store reads it, with the photo', str_contains($page, 'One fufu was not in the bag') && str_contains($page, 'Something was missing') && str_contains($page, 'signature='), substr(strip_tags($page), 0, 300));
    [$code, $page] = admin('GET', '/partner', [], $mamaOwner);
    check('and sees a bar on its board', $code === 200 && str_contains($page, 'A customer waits for their money') && !preg_match('/<a [^>]*data-refund-bar[^>]*\shidden/', $page), $code);
    [$code] = admin('GET', '/partner/refunds', [], $papaOwner);
    [$code2] = admin('POST', "/partner/refunds/{$r->id}/answer", ['agree' => 1], $papaOwner);
    check('another store cannot answer it', $code === 200 && $code2 === 404 && $r->fresh()->status === StoreRefund::ASKED, $code2);

    /* ---------------------------------------------------------------- 4. the store agrees and sends */
    $told();
    admin('POST', "/partner/refunds/{$r->id}/answer", ['agree' => 1], $mamaOwner);
    $r->refresh();
    check('agreed: the store must send 1,500, at its cost', $r->status === StoreRefund::TO_SEND && $r->sender === 'store' && $r->amount === 1500.0 && $r->bearer === 'store', $r->only(['status', 'sender', 'amount', 'bearer']));
    check('no percentage on what is given back: store 4,050, E-Ride 610, owes 1,250', $parts($d) === [4050.0, 640.0, 610.0, 1250.0] && $d->fresh()->refunded_amount === 1500.0 && $d->fresh()->payment_status === 'paid', $parts($d));
    $words = $told();
    check('the customer is told who sends it and where', str_contains($words, 'You get') && str_contains($words, 'Mama Achu') && str_contains($words, $eats->phone), $words);
    [$code, $b] = api('POST', "/api/customer/store-orders/{$d->id}/refund/number", ['phone' => '+237699112233', 'name' => 'Bih Ngwe'], $eats);
    check('another number', $code === 200 && $r->fresh()->phone === '+237699112233', $b);
    admin('POST', "/partner/refunds/{$r->id}/sent", ['reference' => 'MP2512.1'], $mamaOwner);
    check('sent, with its reference', $r->fresh()->status === StoreRefund::SENT && $r->fresh()->sent_ref === 'MP2512.1' && str_contains($told(), 'was sent to you'));
    [$code, $b] = api('POST', "/api/customer/store-orders/{$d->id}/refund/received", ['received' => 0, 'words' => 'Nothing on my phone'], $eats);
    check('"it did not come"', $code === 200 && $r->fresh()->status === StoreRefund::DISPUTED && $todo('food_refunds') === 1, $b);
    admin('POST', "/admin/store-refunds/{$r->id}/dispute", ['was_sent' => 1], $boss);
    check('staff must say what they checked', $r->fresh()->status === StoreRefund::DISPUTED);
    admin('POST', "/admin/store-refunds/{$r->id}/dispute", ['was_sent' => 0, 'note' => 'Wrong number'], $boss);
    check('or it is sent again', $r->fresh()->status === StoreRefund::TO_SEND && $r->fresh()->sent_ref === null);
    admin('POST', "/partner/refunds/{$r->id}/sent", ['reference' => 'MP2512.2'], $mamaOwner);
    api('POST', "/api/customer/store-orders/{$d->id}/refund/received", ['received' => 1], $eats);
    check('received: closed', $r->fresh()->status === StoreRefund::DONE && $r->fresh()->received_at !== null);
    [$code] = $ask($d, ['reason' => 'bad']);
    check('asked once per order', $code !== 200 && StoreRefund::where('store_order_id', $d->id)->count() === 1, $code);
    [$code, $b] = api('GET', "/api/customer/store-orders/{$d->id}", [], $eats);
    $cur = ($b['data']['refund'] ?? $b['data']['order']['refund'])['current'];
    check('the customer reads how it ended', $cur['status'] === 'done' && str_contains($cur['text'], 'MP2512.2') && $cur['can_confirm'] === false, $cur);

    /* ---------------------------------------------------------------- 5. the store refuses: E-Ride decides */
    $e2 = $order($papa);
    $ask($e2, ['reason' => 'bad', 'comment' => 'Cold']);
    $r = $refund($e2);
    check('the whole order when nothing is chosen', $r->asked_amount === 6800.0 && $r->status === StoreRefund::ASKED, $r->toArray());
    admin('POST', "/partner/refunds/{$r->id}/answer", ['agree' => 0], $papaOwner);
    check('a refusal needs words', $r->fresh()->status === StoreRefund::ASKED);
    admin('POST', "/partner/refunds/{$r->id}/answer", ['agree' => 0, 'words' => 'It left hot', 'offer' => 1000], $papaOwner);
    check('refused with an offer: E-Ride decides', $r->fresh()->status === StoreRefund::TO_DECIDE && $r->fresh()->store_offer === 1000.0 && $todo('food_refunds') === 1);
    [$code, $page] = admin('GET', '/admin/store-refunds', [], $boss);
    check('staff read both sides', $code === 200 && str_contains($page, 'It left hot') && str_contains($page, 'Cold') && str_contains($page, 'Papa Grill') && str_contains($page, 'refund-decision'), $code);
    admin('PUT', "/admin/store-refunds/{$r->id}/decide", ['amount' => 999999, 'bearer' => 'store'], $boss);
    check('never more than was paid', $r->fresh()->status === StoreRefund::TO_DECIDE);
    admin('PUT', "/admin/store-refunds/{$r->id}/decide", ['amount' => 0], $boss);
    check('a no needs a reason', $r->fresh()->status === StoreRefund::TO_DECIDE);
    $before = $papa->balance();
    admin('PUT', "/admin/store-refunds/{$r->id}/decide", ['amount' => 2000, 'bearer' => 'store', 'note' => 'The food was cold'], $boss);
    $r->refresh();
    check('2,000 back, at the store\'s cost, and E-Ride sends it', $r->status === StoreRefund::TO_SEND && $r->sender === 'eride' && $r->amount === 2000.0, $r->only(['status', 'sender', 'amount']));
    check('the store earns 1,800 less (its 10% of 2,000 is not taken)', round($before - $papa->balance(), 2) === 1800.0, [$before, $papa->balance()]);
    admin('POST', "/partner/refunds/{$r->id}/sent", ['reference' => 'XXXX'], $papaOwner);
    check('the store cannot say it sent E-Ride\'s money', $r->fresh()->status === StoreRefund::TO_SEND);
    admin('POST', "/admin/store-refunds/{$r->id}/sent", ['reference' => 'MP2512.2'], $boss);
    check('a reference is used once', $r->fresh()->status === StoreRefund::TO_SEND);
    admin('POST', "/admin/store-refunds/{$r->id}/sent", ['reference' => 'ER-1'], $boss);
    check('sent by E-Ride', $r->fresh()->status === StoreRefund::SENT);
    StoreRefund::whereKey($r->id)->update(['sent_at' => now()->subDays(4)]);
    $service->tick();
    check('nobody says it did not come: closed after three days', $r->fresh()->status === StoreRefund::DONE);

    /* ---------------------------------------------------------------- 6. the rider is at fault */
    $d2 = $order($mama);
    $ask($d2, ['reason' => 'damaged', 'comment' => 'All spilled']);
    $r = $refund($d2);
    check('about the way there: straight to E-Ride', $r->status === StoreRefund::TO_DECIDE && $r->driver_id === $driver->id);
    admin('PUT', "/admin/store-refunds/{$r->id}/decide", ['amount' => 6800, 'bearer' => 'rider', 'note' => 'Sorry for this'], $boss);
    $r->refresh();
    check('the store sends it, and is given all of it back', $r->sender === 'store' && $r->store_credit === 6800.0 && $r->driver_charge === 6800.0 && (float)StoreAdjustment::where('store_refund_id', $r->id)->sum('amount') === 6800.0, $r->only(['sender', 'store_credit', 'driver_charge']));
    check('store as if nothing happened, the rider pays', $parts($d2) === [5400.0, -6160.0, 760.0, 1400.0], $parts($d2));
    check('it is in what the rider owes', (float)UserAccount::where('user_id', $driver->id)->value('payable_balance') === 6800.0, UserAccount::where('user_id', $driver->id)->value('payable_balance'));
    app()->terminate();
    check('the rider is told', DB::table('app_notifications')->where('user_id', $driver->id)->where('title', 'like', '%to pay back%')->exists(), DB::table('app_notifications')->where('user_id', $driver->id)->get());
    check('refunded in full', $d2->fresh()->payment_status === 'refunded');
    admin('POST', "/partner/refunds/{$r->id}/sent", ['reference' => 'MP-D2'], $mamaOwner);

    /* ---------------------------------------------------------------- 7. a paid order is stopped */
    $set('store_cancels_paid', 1);
    $p = $order($mama, ['status' => StoreOrder::ACCEPTED], null, false);
    [$code, $body] = admin('POST', "/partner/orders/{$p->id}/reject", ['reason' => 'The gas is finished'], $mamaOwner);
    $r = $refund($p);
    check('the store stops a paid order: all of it goes back at once', $code === 200 && $p->fresh()->status === StoreOrder::CANCELLED && $r?->status === StoreRefund::TO_SEND && $r->amount === 6000.0 && $r->source === 'store_cancelled' && $p->fresh()->payment_status === 'refunded', [$code, $body, $r?->toArray()]);
    check('nothing is earned or owed for it', $parts($p) === [0.0, 0.0, 0.0, 0.0], $parts($p));
    $set('store_cancels_paid', 0);
    $p2 = $order($mama, ['status' => StoreOrder::ACCEPTED], null, false);
    [$code] = admin('POST', "/partner/orders/{$p2->id}/reject", ['reason' => 'No gas'], $mamaOwner);
    check('unless the setting says no', $code === 422 && $p2->fresh()->status === StoreOrder::ACCEPTED, $code);
    // No rider came: the store gives the money back itself, even when it may not stop paid orders.
    $n = $order($mama, ['status' => StoreOrder::RIDER_REQUESTED, 'ready_at' => now()->subMinutes(50)], null, false);
    [, $page] = admin('GET', '/partner/orders/feed', [], $mamaOwner);
    $line = collect(json_decode($page, true)['orders'])->firstWhere('id', $n->id);
    [$code] = admin('POST', "/partner/orders/{$n->id}/reject", ['reason' => 'No rider came'], $mamaOwner);
    $r = $refund($n);
    check('no rider: the store gives all the money back itself', $line['can_cancel'] === true && $line['no_rider'] === true && $code === 200 && $n->fresh()->status === StoreOrder::CANCELLED && $r?->status === StoreRefund::TO_SEND && $r->amount === 6000.0 && $r->source === 'no_rider' && $r->bearer === 'store' && (float)$r->store_credit === 0.0, [$line['can_cancel'], $code, $r?->toArray()]);
    // Or the customer asks first: it is late and nobody brought it.
    $n2 = $order($mama, ['status' => StoreOrder::RIDER_REQUESTED, 'ready_at' => now()->subMinutes(90)], null, false);
    check('no rider: or the customer asks for it', app(StoreRefundService::class)->canAsk($n2)['ok'] === true, app(StoreRefundService::class)->canAsk($n2));
    $n2->update(['status' => StoreOrder::CANCELLED]);
    $set('store_cancels_paid', 1);
    [$code, $page] = admin('POST', "/admin/store-orders/{$p2->id}/cancel", ['reason' => 'The store burned', 'refund' => 1, 'bearer' => 'eride'], $boss);
    $r = $refund($p2);
    check('staff stop it, and E-Ride pays the store for the food', $p2->fresh()->status === StoreOrder::CANCELLED && $r->store_credit === 6000.0 && $r->sender === 'store' && StoreAdjustment::where('store_order_id', $p2->id)->value('reason') === 'no_rider_covered', $r?->toArray());

    // Not there long after it was ready: the customer may ask, and a yes stops the order.
    $late = $order($mama, ['status' => StoreOrder::ACCEPTED, 'ready_at' => now()->subMinutes(30)], null, false);
    check('not yet late: from when', $service->canAsk($late)['ok'] === false && $service->canAsk($late)['from'] !== null);
    StoreOrder::whereKey($late->id)->update(['ready_at' => now()->subMinutes(90)]);
    [$code, $b] = $ask($late, ['reason' => 'closed']);
    admin('POST', '/partner/refunds/' . $refund($late)?->id . '/answer', ['agree' => 1], $mamaOwner);
    check('90 minutes later: asked, agreed, and the order stops', $code === 200 && $late->fresh()->status === StoreOrder::CANCELLED && $refund($late)->status === StoreRefund::TO_SEND, [$b, $late->fresh()->status]);

    /* ---------------------------------------------------------------- 8. the delivery fails */
    $f = $order($papa, ['status' => StoreOrder::PICKED_UP, 'trip' => RETURNING, 'picked_up_at' => now()->subMinutes(50)]);
    app(StoreOrderService::class)->syncFromTrip($f);
    $r = $refund($f);
    check('not delivered: E-Ride decides, nothing is settled yet', $f->fresh()->status === StoreOrder::DELIVERY_FAILED && $r?->status === StoreRefund::TO_DECIDE && $f->fresh()->settled_at === null && $todo('food_attention') === 1, [$f->fresh()->status, $r?->toArray()]);
    $service->decide($r, $boss, 6000, 'store', null);
    check('the food back at the store\'s cost: it earns nothing, the rider keeps the fare', $parts($f) === [0.0, 640.0, 160.0, 0.0] && $f->fresh()->settled_at !== null, $parts($f));
    $f2 = $order($papa, ['status' => StoreOrder::PICKED_UP, 'trip' => RETURNING, 'picked_up_at' => now()->subMinutes(50)]);
    app(StoreOrderService::class)->syncFromTrip($f2);
    $service->decide($refund($f2), $boss, 0, '', 'You did not answer the rider for 20 minutes.');
    check('the customer was not there: no refund, and the store is paid', $refund($f2)->status === StoreRefund::REFUSED && $parts($f2) === [5400.0, 640.0, 760.0, 0.0] && str_contains($told(), 'did not answer the rider'), $parts($f2));

    /* ---------------------------------------------------------------- 9. nobody answers, nobody sends */
    $n = $order($mama);
    $ask($n, ['reason' => 'wrong']);
    $r = $refund($n);
    StoreRefund::whereKey($r->id)->update(['answer_by' => now()->subMinute()]);
    $service->tick();
    check('no answer in time: E-Ride decides', $r->fresh()->status === StoreRefund::TO_DECIDE && $r->fresh()->store_answer === 'none');
    $set('store_refund_no_answer', 'accept');
    $n2 = $order($mama);
    $ask($n2, ['reason' => 'wrong']);
    $r2 = $refund($n2);
    StoreRefund::whereKey($r2->id)->update(['answer_by' => now()->subMinute()]);
    $service->tick();
    check('or it is accepted, when the setting says so', $r2->fresh()->status === StoreRefund::TO_SEND && $r2->fresh()->bearer === 'store');
    check('customers pay the store while it is in order', $mama->fresh()->takesOwnPayments());
    StoreRefund::whereKey($r2->id)->update(['send_by' => now()->subMinute()]);
    $service->tick();
    check('not sent in time: its customers pay E-Ride\'s Fapshi for now', !$mama->fresh()->takesOwnPayments() && $mama->fresh()->connected() && StoreMoney::heldFor($mama->fresh()) === ['refund'] && $todo('food_refunds_late') === 1);
    [$code, $b] = api('POST', '/api/customer/store-orders/quote', ['store_id' => $mama->id, 'fulfilment' => 'pickup', 'arrive_at' => now()->addHour()->toIso8601String(), 'items' => [['item_id' => $dishes[0]->id, 'quantity' => 1]]], $eats);
    check('and can still order', $code === 200 && $b['data']['ok'] === true, $b);
    [, $page] = admin('GET', '/partner/payments', [], $mamaOwner);
    check('the store is told why', str_contains($page, 'You did not send a refund in time') && str_contains($page, 'For now your customers pay E-Ride'), $page === '' ? 'empty' : substr(strip_tags($page), 0, 400));
    $set('store_late_action', 'pause');
    [, $b] = api('POST', '/api/customer/store-orders/quote', ['store_id' => $mama->id, 'fulfilment' => 'pickup', 'arrive_at' => now()->addHour()->toIso8601String(), 'items' => [['item_id' => $dishes[0]->id, 'quantity' => 1]]], $eats);
    check('with "pause", no order', $b['data']['ok'] === false && $b['data']['problems'], $b);
    $set('store_late_action', 'nothing');
    check('with "nothing", all goes on', $mama->fresh()->takesOwnPayments() && StoreMoney::refusal($mama->fresh()) === null);
    $set('store_late_action', 'fallback');
    admin('POST', "/admin/store-refunds/{$r2->id}/take-over", [], $boss);
    check('E-Ride sends it instead: the store owes it, and is free again', $r2->fresh()->sender === 'eride' && StoreAdjustment::where('store_refund_id', $r2->id)->where('reason', 'eride_sent_it')->value('amount') == -6800 && $mama->fresh()->takesOwnPayments(), $r2->fresh()->toArray());
    $set('store_refund_no_answer', 'eride');
    $service->decide($r->fresh(), $boss, 0, '', 'The photo shows the right food.');

    /* ---------------------------------------------------------------- 10. what the store owes: statements */
    StoreRefund::where('brand_id', $mama->id)->where('status', StoreRefund::TO_SEND)->update(['status' => StoreRefund::DONE]);
    $owed = StoreMoney::owed($mama->fresh());
    $orders = (float)StoreOrder::where('store_id', $mama->id)->where('paid_to', 'shop')->whereNotNull('settled_at')->sum('owed_to_eride');
    $credits = (float)StoreAdjustment::where('store_id', $mama->id)->sum('amount');
    check('owed now: its orders, less what E-Ride owes it', $owed['unbilled'] === $orders && $owed['credits'] === $credits && $owed['total'] === max(0.0, round($orders - $credits, 2)), [$owed, $orders, $credits]);
    StoreOrder::where('store_id', $mama->id)->whereNotNull('settled_at')->update(['settled_at' => now()->subWeek()->startOfWeek()->addHours(10)]);
    StoreAdjustment::where('store_id', $mama->id)->update(['created_at' => now()->subWeek()->startOfWeek()->addHours(11)]);
    app(StoreStatementService::class)->generate();
    $st = StoreStatement::where('store_id', $mama->id)->get();
    check('Monday: one statement, with its corrections, never below zero', $st->count() === 1 && (float)$st[0]->credits === $credits && (float)$st[0]->amount === max(0.0, round($orders - $credits, 2)), $st->toArray());
    $carried = StoreAdjustment::where('store_id', $mama->id)->where('reason', 'carried')->whereNull('settled_in')->sum('amount');
    check('what E-Ride still owes waits for the next one', round((float)$carried, 2) === max(0.0, round($credits - $orders, 2)), $carried);
    check('made once', app(StoreStatementService::class)->generate() === 0);
    StoreAdjustment::where('store_id', $mama->id)->whereNull('settled_in')->update(['settled_in' => 'balance']);

    $big = $order($mama, ['delivery_fee' => 800], [[$dishes[0], 10]]);
    $r = null;
    $limitOwed = StoreMoney::owed($mama->fresh())['total'];
    admin('POST', "/admin/stores/{$mama->id}/money-terms", ['owed_limit' => $limitOwed - 1, 'commission_pct' => 5], $boss);
    check('over its own limit: held', $mama->fresh()->limit_reached_at !== null && !$mama->fresh()->takesOwnPayments() && $todo('stores_over_limit') === 1, [$limitOwed, $mama->fresh()->only(['owed_limit', 'limit_reached_at'])]);
    [$code, , $res] = admin('POST', '/partner/payments/pay-now', [], $mamaOwner);
    $early = StoreStatement::where('store_id', $mama->id)->where('early', 1)->first();
    check('it pays now, before Monday', $early && (float)$early->amount === $limitOwed && $code === 302, [$code, $early?->toArray(), session('fapshi_error')]);
    app(StoreStatementService::class)->markPaid($early, 'Fapshi TEST', null);
    check('paid: free again', $mama->fresh()->limit_reached_at === null && $mama->fresh()->takesOwnPayments() && StoreMoney::owed($mama->fresh())['total'] === 0.0, StoreMoney::owed($mama->fresh()));
    check('its own percentage counts from the next order', StoreMoney::commissionPercent($mama->fresh()) === 5.0 && $big->fresh()->commission_pct === 10.0);

    // Refunded after its statement: the difference is on the next one.
    $ask($big, ['reason' => 'bad', 'items' => [['id' => $big->items[0]->id, 'quantity' => 5]]]);
    $rb = $refund($big);
    $service->storeAnswers($rb, $mamaOwner, true);
    check('refunded after its statement: 1,500 of percentage goes back on the next', (float)StoreAdjustment::where('store_refund_id', $rb->id)->where('reason', 'rates_changed')->value('amount') === 1500.0, StoreAdjustment::where('store_refund_id', $rb->id)->get()->toArray());
    $service->markSent($rb->fresh(), $mamaOwner, 'store', 'MP-BIG');

    // A correction by staff, and an amount taken from what E-Ride holds.
    admin('POST', "/admin/stores/{$mama->id}/adjustments", ['side' => 'store_owes', 'amount' => 2500, 'note' => 'Bags bought by E-Ride'], $boss);
    check('a correction: 2,500 more, less 1,500', StoreMoney::owed($mama->fresh())['total'] === 1000.0, StoreMoney::owed($mama->fresh()));
    $b0 = $papa->balance();
    admin('POST', "/admin/stores/{$papa->id}/adjustments", ['side' => 'eride_owes', 'amount' => 700, 'note' => 'Broken plate'], $boss);
    check('without its own Fapshi, it goes with the payouts', $papa->balance() === $b0 + 700, [$b0, $papa->balance()]);

    /* ---------------------------------------------------------------- 11. paid too late, or twice */
    $x = $order($mama, ['status' => StoreOrder::CANCELLED, 'payment_status' => 'unpaid', 'paid_at' => null], null, false);
    $lateId = 'TXLATE01';
    $fapshi[$lateId] = ['transId' => $lateId, 'status' => 'SUCCESSFUL', 'amount' => 6180, 'externalId' => 'store-late-1'];
    $lp = StorePayment::create(['store_order_id' => $x->id, 'store_id' => $mama->id, 'purpose' => 'order', 'environment' => 'test', 'external_id' => 'store-late-1', 'trans_id' => $lateId, 'amount' => 6180, 'fee' => 180, 'status' => 'pending', 'initiated_at' => now()]);
    app(StorePaymentService::class)->sync($lp);
    app(StorePaymentService::class)->sync($lp->fresh());
    $rx = $refund($x);
    check('paid after it was closed: the store sends all of it back, fee included, once', $rx?->source === 'late_payment' && $rx->amount === 6180.0 && $rx->sender === 'store' && StoreRefund::where('store_order_id', $x->id)->count() === 1 && $x->fresh()->refunded_amount == 0, $rx?->toArray());

    /* ---------------------------------------------------------------- 12. checking with Fapshi */
    $good = StorePayment::where('store_order_id', $o->id)->first();
    [$code] = admin('POST', "/admin/store-money/payments/{$good->id}/check", [], $boss);
    check('the same at Fapshi', $good->fresh()->check_result === 'ok', $good->fresh()->only(['check_result', 'check_note']));
    $fapshi[$good->trans_id]['amount'] = 100;
    app(StorePaymentService::class)->check($good->fresh());
    check('not the same: a to-do for staff', $good->fresh()->check_result === 'mismatch' && $todo('food_payment_problems') === 1, $good->fresh()->check_note);
    unset($fapshi[$good->trans_id]);
    StorePayment::whereKey($good->id)->update(['checked_at' => null]);
    app(StorePaymentService::class)->checkRecent();
    check('the nightly look finds one Fapshi does not know', $good->fresh()->check_result === 'missing', $good->fresh()->check_result);

    /* ---------------------------------------------------------------- 13. own Fapshi required */
    $set('store_own_payments_required', 1);
    $q = fn($s, $dish) => api('POST', '/api/customer/store-orders/quote', ['store_id' => $s->id, 'fulfilment' => 'pickup', 'arrive_at' => now()->addHour()->toIso8601String(), 'items' => [['item_id' => $dish->id, 'quantity' => 1]]], $eats)[1]['data'];
    check('required: a store without its own takes no orders', $q($papa, $papaDishes[0])['ok'] === false && $q($mama, $dishes[0])['ok'] === true);
    admin('POST', "/admin/stores/{$papa->id}/money-terms", ['own_payments_exempt' => 1], $boss);
    check('unless it is exempt', $q($papa, $papaDishes[0])['ok'] === true);
    $set('store_own_payments_required', 0);

    /* ---------------------------------------------------------------- 14. the pages, and who may open them */
    foreach (['/admin/store-refunds?tab=all', '/admin/store-refunds?tab=sent&search=MP', '/admin/store-money', '/admin/store-money?tab=orders', '/admin/store-money?tab=payments', '/admin/store-money?tab=payments&only=problems', "/admin/store-orders/{$d2->id}", "/admin/store-orders/{$f->id}", "/admin/store-orders/{$n->id}", '/admin/store-orders?status=attention', "/admin/stores/{$mama->id}/payouts", "/admin/stores/{$papa->id}/payouts", '/admin/store-settings', '/admin/business-pulse'] as $uri) {
        [$code, $page] = admin('GET', $uri, [], $boss);
        check("admin page $uri", $code === 200 && strlen($page) > 3000, [$code, substr(strip_tags($page), 0, 300)]);
    }
    foreach (['/partner', '/partner/refunds', '/partner/payments', '/partner/earnings', '/partner/orders/history', '/partner/team'] as $uri) {
        foreach (['Mama' => $mamaOwner, 'Papa' => $papaOwner] as $whose => $owner) {
            [$code, $page] = admin('GET', $uri, [], $owner);
            check("partner page $uri ($whose)", $code === 200 && strlen($page) > 3000, [$code, substr(strip_tags($page), 0, 300)]);
        }
    }
    [$code, , $res] = admin('GET', '/admin/store-money/export', [], $boss);
    ob_start();
    $res->sendContent();
    $csv = ob_get_clean();
    check('the spreadsheet has every order', $code === 200 && substr_count($csv, "\n") > 10 && str_contains($csv, (string)$d2->ref_id) && str_contains($csv, 'Driver part'), substr($csv, 0, 400));
    app()->setLocale('fr');
    [$code, $page] = admin('GET', '/admin/store-refunds?tab=all', [], $boss);
    check('no raw key on the refund page', !preg_match('/>[a-z]+_[a-z_]+</', $page));
    app()->setLocale('en');

    // A delivered order is rated once: on the order, its rider included. A parcel stays rated by itself.
    $kinds = function () use ($eats) {
        [, $b] = api('GET', '/api/customer/activity', [], $eats);
        $all = []; array_walk_recursive($b, function ($v, $k) use (&$all) { if (is_string($v)) { $all[] = $v; } });
        return $all;
    };
    $topay = $order($mama, ['status' => StoreOrder::AWAITING_PAYMENT, 'payment_status' => 'unpaid', 'confirmed_at' => now(), 'pay_by' => now()->addMinutes(9)], null, false);
    [, $b] = api('GET', '/api/customer/activity', [], $eats);
    $card = null; $find = function ($n) use (&$find, &$card, $topay) { if (is_array($n)) { if (($n['id'] ?? null) === $topay->id) { $card = $n; } foreach ($n as $v) { $find($v); } } };
    $find($b);
    $asked = StorePresenter::order($topay->fresh(['store']));
    check('the card that says what to pay counts the Mobile Money fee', $card && str_contains(json_encode($card), (string)(int)($topay->total + $asked['mobile_money_fee'])) && $asked['mobile_money_fee'] > 0, [$card, $asked['mobile_money_fee']]);
    $topay->update(['status' => StoreOrder::CANCELLED]);
    $back = StoreRefund::where('customer_id', $topay->customer_id)->latest('created_at')->first();
    $kindOf = function () use ($eats, $back) { [, $b] = api('GET', '/api/customer/activity', [], $eats); $k = [];
        $walk = function ($n) use (&$walk, &$k, $back) { if (is_array($n)) { if (($n['id'] ?? null) === $back->store_order_id && str_starts_with((string)($n['kind'] ?? ''), 'food_refund')) { $k[] = $n['kind'] . '/' . $n['group']; } foreach ($n as $v) { $walk($v); } } }; $walk($b); return $k; };
    StoreRefund::where('customer_id', $topay->customer_id)->where('id', '!=', $back->id)->update(['status' => StoreRefund::DONE]);
    $was = $back->status;
    $back->update(['status' => StoreRefund::TO_DECIDE]); $a1 = $kindOf();
    $back->update(['status' => StoreRefund::SENT, 'sent_at' => now()]); $a2 = $kindOf();
    $back->update(['status' => StoreRefund::DONE]); $a3 = $kindOf();
    check('your activity follows a refund: in progress, then to confirm, then gone', $a1 === ['food_refund/progress'] && $a2 === ['food_refund_sent/now'] && $a3 === [], [$a1, $a2, $a3]);
    $back->update(['status' => $was]);
    $rated = $order($mama);
    DB::table('trip_requests')->where('id', $rated->trip_request_id)->update(['payment_status' => 'paid', 'updated_at' => now()->addSecond()]);
    $all = $kinds();
    check('a food delivery is not asked to be rated twice', $rated->trip_request_id && in_array($rated->id, $all, true) && !in_array($rated->trip_request_id, $all, true), $all);
    StoreOrder::whereKey($rated->id)->update(['trip_request_id' => null]);
    check('a parcel without an order still is', in_array($rated->trip_request_id, $kinds(), true));

    // Days in words, not 27/12.
    $r26 = new StoreRefund(['status' => StoreRefund::TO_SEND, 'sender' => 'store', 'amount' => 500, 'phone' => '+237677000001']);
    $r26->send_by = '2026-12-28 16:55:00';
    check('the day is in words', str_contains(json_encode(\Modules\StoreManagement\Transformers\RefundPresenter::one($r26, $rated)), '28 Dec, 16:55'), json_encode(\Modules\StoreManagement\Transformers\RefundPresenter::one($r26, $rated)));

    // The settings page saves every rule.
    $s = StoreSettings::all();
    $form = array_intersect_key($s, array_flip(['service_label', 'partner_response_minutes', 'rider_lead_minutes', 'parcel_weight', 'own_delivery_max_km', 'own_delivery_share_percent', 'my_riders_first_seconds', 'reseller_min_percent', 'reseller_max_percent', 'reseller_window_days', 'reseller_min_payout', 'statement_due_days']));
    $new = ['refund_ask_hours' => 72, 'refund_late_minutes' => 45, 'refund_answer_hours' => 12, 'refund_no_answer' => 'accept', 'refund_send_hours' => 24, 'refund_close_days' => 5, 'refund_photo' => 'required', 'refund_rider_percent' => 50, 'no_rider_bearer' => 'eride', 'owed_limit' => 30000,
        'owed_warn_percent' => 70, 'late_action' => 'pause', 'fee_payer' => 'store', 'fee_percent' => 2.5, 'commission_percent' => 8, 'payment_check_days' => 7, 'statement_pause_days' => 9];
    $flags = ['status' => 1, 'refund_status' => 0, 'refund_fee_back' => 1, 'failed_fee_on_store' => 0, 'own_payments_required' => 1, 'statement_from_balance' => 0, 'payment_check' => 0, 'store_cancels_paid' => 0, 'own_payments_status' => 1, 'own_delivery_status' => 1, 'my_riders_status' => 1, 'reseller_status' => 1];
    admin('PUT', '/admin/store-settings', $form + $new + $flags, $boss);
    Illuminate\Support\Facades\Cache::flush();
    \App\Lib\BusinessSettingCache::flush();
    $now = StoreSettings::all();
    $wrong = array_filter($new + $flags, fn($v, $k) => $now[$k] != $v, ARRAY_FILTER_USE_BOTH);
    check('every rule is saved from the settings page', $wrong === [], [$wrong, session('errors')?->all()]);
    check('the store pays the fee: nothing on top', $q($mama->fresh(), $dishes[0])['mobile_money_fee'] == 0, $q($mama->fresh(), $dishes[0]));
    $z = $order($mama);
    [$code] = $ask($z, ['reason' => 'missing']);
    check('refunds off: not asked in the app', $code !== 200 && !$refund($z), $code);
    admin('POST', "/admin/store-orders/{$z->id}/refund", ['amount' => 500, 'words' => 'Called us'], $boss);
    check('but staff can open one', $refund($z)?->source === 'staff' && $refund($z)->status === StoreRefund::TO_DECIDE);
});
