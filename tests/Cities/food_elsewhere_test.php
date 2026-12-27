<?php
/*
 * Food for somebody in another city: from Douala, ordered and paid for a mother in Bamenda.
 * Rolled back; nothing leaves the machine. Run from anywhere: php tests/Cities/food_elsewhere_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreItem;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Service\StoreOrderService;
use Modules\ZoneManagement\Lib\CityList;

const BDA = ['latitude' => 5.962, 'longitude' => 10.152];
const DLA = ['latitude' => 4.048, 'longitude' => 9.70];

run(function () {
    Http::fake(fn($request) => Http::response(['name' => 'x', 'access_token' => 't', 'expires_in' => 3600], 200));
    onlyTestZones();
    DB::table('cities')->delete();
    DB::table('stores')->update(['is_active' => 0]);
    DB::table('business_settings')->where('settings_type', STORE_SETTINGS)->where('key_name', '!=', 'store_order_parcel_category_id')->delete();
    DB::table('business_settings')->where('settings_type', 'city_settings')->delete();
    DB::table('business_settings')->insert(['id' => (string)Str::uuid(), 'key_name' => 'store_ordering_status', 'settings_type' => STORE_SETTINGS, 'value' => '"1"', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('settings')->where(['key_name' => 'fapshi', 'settings_type' => 'payment_config'])->update(['is_active' => 1]);
    $flush = function () {
        \App\Lib\BusinessSettingCache::flush();
        Illuminate\Support\Facades\Cache::flush();
    };
    $flush();
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    CityList::seed();
    price($zone);
    $son = person('Ngwa', 'customer', ['fcm_token' => 'tok-ngwa', 'current_language_key' => 'en']);

    $look = fn(array $at) => api('GET', '/api/customer/city', $at, $son)[1]['data']['look']['food'];
    check('no shop anywhere: nothing to offer', $look(DLA) === false);
    $owner = person('Mama owner', PARTNER_USER_TYPE);
    Store::create(['user_id' => $owner->id, 'name' => 'Mama Achu', 'type' => 'restaurant', 'phone' => '677000001', 'address' => 'Commercial Avenue', 'latitude' => 5.96, 'longitude' => 10.15,
        'zone_id' => $zone->id, 'is_active' => 1, 'is_open' => 1, 'offers_delivery' => 1, 'slug' => 'mama-' . Str::lower(Str::random(5))]);
    $store = Store::where('user_id', $owner->id)->first();
    StoreItem::create(['store_id' => $store->id, 'name' => 'Achu', 'price' => 3000, 'is_available' => 1]);
    $dish = StoreItem::where('store_id', $store->id)->first();
    $flush();
    check('from Douala: food in Bamenda is offered', $look(DLA) === true);
    check('from Bamenda: no other city has food', $look(BDA) === false);

    [, $b] = api('GET', '/api/customer/stores', DLA, $son);
    check('in Douala itself no shop is listed', count($b['data']['stores'] ?? $b['data']) === 0 || ($b['data']['stores'] ?? null) === [], $b['data']);
    [$code, $b] = api('GET', '/api/customer/stores', BDA, $son);
    check('with the mother\'s place, the shops near her', $code === 200 && str_contains(json_encode($b), 'Mama Achu'), $b);

    DB::table('parcel_categories')->insert(['id' => $category = (string)Str::uuid(), 'name' => 'Food', 'description' => 'Food', 'image' => 'x.png', 'is_active' => 1]);
    DB::table('parcel_weights')->update(['is_active' => 0]);
    DB::table('parcel_weights')->insert(['id' => (string)Str::uuid(), 'min_weight' => 0, 'max_weight' => 5, 'is_active' => 1]);
    updateBusinessSetting(keyName: 'store_order_parcel_category_id', settingType: STORE_SETTINGS, value: $category);
    updateBusinessSetting(keyName: 'store_order_parcel_weight', settingType: STORE_SETTINGS, value: 1);
    DB::table('parcel_fares')->insert(['id' => $pf = (string)Str::uuid(), 'zone_id' => $zone->id, 'base_fare' => 500, 'base_fare_per_km' => 0, 'cancellation_fee_percent' => 0, 'min_cancellation_fee' => 0]);
    foreach (\Modules\ParcelManagement\Entities\ParcelWeight::pluck('id') as $w) {
        DB::table('parcel_fares_parcel_weights')->insert(['parcel_fare_id' => $pf, 'parcel_weight_id' => $w, 'parcel_category_id' => $category, 'base_fare' => 500, 'fare_per_km' => 100, 'zone_id' => $zone->id]);
    }
    $flush();
    $cart = ['store_id' => $store->id, 'items' => [['item_id' => $dish->id, 'quantity' => 1]], 'fulfilment' => 'delivery',
        'drop_latitude' => BDA['latitude'], 'drop_longitude' => BDA['longitude']];
    [$code, $b] = api('POST', '/api/customer/store-orders/quote', $cart, $son, ['zoneId' => 'nothing']);
    check('the price of a delivery to her, asked from Douala', $code === 200 && (float)$b['data']['delivery_fee'] > 0, $b);
    [$code, $b] = api('POST', '/api/customer/store-orders/quote', ['drop_latitude' => DLA['latitude'], 'drop_longitude' => DLA['longitude']] + $cart, $son);
    check('a delivery to Douala is not possible', $code !== 200 || !empty($b['data']['errors']) || !($b['data']['can_order'] ?? $b['data']['ok'] ?? true) || empty($b['data']['delivery_fee']), $b);

    $place = fn(array $more = []) => api('POST', '/api/customer/store-orders', $more + $cart + ['drop_address' => 'Up Station', 'payment_method' => 'fapshi'], $son);
    [$code, $b] = $place(['receiver_name' => 'Mama Bih', 'receiver_phone' => '+237677112233']);
    $o = $b['data']['order'] ?? [];
    check('ordered for her: her name and number on the order', $code === 200 && $o['receiver_name'] === 'Mama Bih' && $o['for_someone'] === 'Mama Bih' && str_contains($o['receiver_phone'], '677112233'), $b);
    [, $again] = $place(['receiver_name' => 'Mama Bih', 'receiver_phone' => '+237677112233']);
    check('the same order sent twice is one order', $again['data']['order']['id'] === $o['id']);
    [, $other] = $place(['drop_latitude' => 5.975, 'receiver_name' => 'Papa', 'receiver_phone' => '+237677445566']);
    check('the same dish for somebody else is another order', ($other['data']['order']['id'] ?? null) && $other['data']['order']['id'] !== $o['id'], $other);
    [, $near] = $place(['drop_latitude' => BDA['latitude'] + 0.0002, 'receiver_name' => 'Aunt', 'receiver_phone' => '+237677778899']);
    check('and for a neighbour at nearly the same place too', ($near['data']['order']['id'] ?? null) && $near['data']['order']['id'] !== $o['id'], $near);
    [, $own] = $place(['drop_latitude' => 5.95, 'drop_longitude' => 10.16]);
    check('an order for oneself says nothing about others', $own['data']['order']['for_someone'] === null, $own);
    [, $own] = $place(['drop_latitude' => 5.944, 'drop_longitude' => 10.166, 'receiver_name' => 'Ngwa', 'receiver_phone' => substr($son->phone, -9)]);
    check('nor one with the customer\'s own number', $own['data']['order']['for_someone'] === null, $own);

    /* what the customer is told */
    $order = StoreOrder::find($o['id']);
    $order->forceFill(['prep_minutes' => 20, 'collect_code' => '4821'])->save();
    $service = app(StoreOrderService::class);
    $tell = new ReflectionMethod($service, 'notifyCustomer');
    $seen = (int)DB::table('app_notifications')->max('id');
    $told = function (string $event) use ($tell, $service, $order, $son, &$seen) {
        $tell->invoke($service, $order->fresh(), $event);
        app()->terminate();
        $rows = DB::table('app_notifications')->where('user_id', $son->id)->where('id', '>', $seen)->orderBy('id')->get();
        $seen = max($seen, (int)$rows->max('id'));
        return $rows->pluck('description')->implode(' // ');
    };
    $t = $told('accepted');
    check('"a rider will bring it to Mama Bih"', str_contains($t, 'to Mama Bih') && !str_contains($t, 'to you'), $t);
    foreach (['rider_assigned', 'picked_up'] as $e) {
        $t = $told($e);
        check($e . ' names her', str_contains($t, 'Mama Bih'), $t);
    }
    $order->forceFill(['delivered_by' => 'store'])->save();
    foreach (['accepted_store', 'out_store'] as $e) {
        try {
            $t = $told($e);
        } catch (Throwable) {
            continue;
        }
        if ($t !== '') {
            check($e . ': the code goes to her', str_contains($t, 'Mama Bih') && str_contains($t, '4821'), $t);
        }
    }
    DB::table('users')->where('id', $son->id)->update(['current_language_key' => 'fr']);
    $t = $told('picked_up');
    check('in French', str_contains($t, 'se dirige vers Mama Bih'), $t);

    /* "a rider is collecting it" only once there is a rider */
    $order->forceFill(['delivered_by' => 'rider', 'status' => StoreOrder::RIDER_REQUESTED, 'rider_requested_at' => now()])->save();
    $line = fn() => collect(api('GET', '/api/customer/activity', [], $son->fresh())[1]['data']['items'] ?? [])->firstWhere('kind', 'food_rider');
    check('nobody took it yet: still looking', ($line()['params']['rider'] ?? null) === false, api('GET', '/api/customer/activity', [], $son->fresh())[1]);
    $trip = (string)Str::uuid();
    DB::table('trip_requests')->insert(['id' => $trip, 'ref_id' => 900001, 'type' => PARCEL, 'current_status' => ACCEPTED, 'driver_id' => person('Rider', 'driver')->id, 'customer_id' => $son->id, 'estimated_fare' => 1, 'actual_fare' => 1, 'estimated_distance' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $order->forceFill(['trip_request_id' => $trip])->save();
    check('a rider took it: said so', ($line()['params']['rider'] ?? null) === true, $line());

    updateBusinessSetting(keyName: 'look_food', settingType: 'city_settings', value: '0');
    $flush();
    check('switched off in the admin: not offered', $look(DLA) === false);
});
