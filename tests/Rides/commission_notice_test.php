<?php
/*
 * E-Ride's commission: drivers are told before it changes, it starts on the day that was said, and a trip
 * already accepted keeps the old one, also when the fare is worked out after the change. Rolled back.
 *   php tests/Rides/commission_notice_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing';

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Lib\TripCommission;
use Modules\UserManagement\Entities\User;

run(function () {
    Http::fake(fn() => Http::response(['routes' => [['distanceMeters' => 3000, 'duration' => '400s', 'staticDuration' => '400s', 'polyline' => ['encodedPolyline' => 'x']]], 'access_token' => 't', 'expires_in' => 3600], 200));
    onlyTestZones();
    DB::table('business_settings')->where('settings_type', TRIP_SETTINGS)->where('key_name', 'booking_deposit_status')->update(['value' => json_encode('0')]);
    updateBusinessSetting(keyName: 'trip_commission', settingType: BUSINESS_SETTINGS, value: '10');
    updateBusinessSetting(keyName: 'vat_percent', settingType: BUSINESS_SETTINGS, value: '10');
    $fresh = function () { \App\Lib\BusinessSettingCache::flush(); Cache::flush(); };
    $fresh();
    DB::table('users')->update(['fcm_token' => null]);
    $boss = User::where('user_type', 'super-admin')->first() ?? person('Head Office', 'super-admin');
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    $fare = price($zone, 300, 200);
    $anna = person('Anna');
    $english = driverAt('Fon', 5.961, 10.151);
    $french = driverAt('Awa', 5.962, 10.152);
    DB::table('users')->where('id', $french->id)->update(['current_language_key' => 'fr']);
    DB::table('users')->where('id', $english->id)->update(['current_language_key' => 'en']);
    $book = function (User $rider) use ($zone, $fare) {
        [, $b] = api('POST', '/api/customer/ride/create', ['pickup_coordinates' => '[5.96,10.15]', 'destination_coordinates' => '[5.98,10.17]', 'pickup_address' => 'A', 'destination_address' => 'B', 'type' => 'ride_request', 'ride_request_type' => 'regular',
            'customer_coordinates' => '[5.96,10.15]', 'customer_request_coordinates' => '[5.96,10.15]', 'estimated_distance' => '3', 'estimated_time' => '7', 'estimated_fare' => 990, 'actual_fare' => 990,
            'payment_method' => 'cash', 'bid' => 0, 'zone_id' => $zone->id, 'vehicle_category_id' => $fare->vehicle_category_id], $rider);
        return TripRequest::find($b['data']['id'] ?? null) ?? check('booked', false, $b);
    };
    $take = fn(TripRequest $t, User $d) => api('POST', '/api/driver/ride/trip-action', ['trip_request_id' => $t->id, 'action' => 'accepted'], $d->fresh());
    $end = function (TripRequest $t) {
        DB::table('trip_requests')->where('id', $t->id)->update(['current_status' => COMPLETED]);
        DB::table('trip_status')->where('trip_request_id', $t->id)->update(['ongoing' => now()->subMinutes(7), 'completed' => now()]);
        DB::table('trip_request_coordinates')->where('trip_request_id', $t->id)->update(['drop_coordinates' => DB::raw('destination_coordinates')]);
        [$code, $b] = api('GET', '/api/customer/ride/final-fare', ['trip_request_id' => $t->id], User::find($t->customer_id));
        $t = $t->fresh();
        $net = (float)$t->paid_fare / 1.1;
        return $code === 200 ? round(((float)$t->fee->admin_commission - $net * 0.1) / $net * 100, 1) : $b;
    };

    // 1. Staff type a new one.
    [$code, $html] = admin('GET', '/admin/business/setup/info/settings', [], $boss);
    check('the page opens and asks from when', $code === 200 && str_contains($html, 'commission_from'), $code);
    $first = $book($anna);
    check('a driver takes a ride at 10%', $take($first, $english)[0] === 200 && $first->fresh()->driver_id === $english->id);
    $day = today()->addDays(7)->toDateString();
    admin('POST', '/admin/business/setup/info/update-settings', ['trip_commission' => '12.5', 'commission_from' => $day, 'vat_percent' => '10'], $boss);
    app()->terminate();
    $fresh();
    check('nothing changes today', TripCommission::current() === 10.0 && TripCommission::next()['percent'] == 12.5 && TripCommission::next()['from'] === $day, TripCommission::next());
    $note = fn(User $u) => DB::table('app_notifications')->where('user_id', $u->id)->where('action', 'commission')->latest('id')->first();
    check('every driver is told, with the day', str_contains((string)$note($english)?->description, 'it is 12.5% of a trip, instead of 10%') && str_contains($note($english)->description, Carbon::parse($day)->isoFormat('D MMMM YYYY')), $note($english));
    check('in their language', $note($french) && !str_contains($note($french)->description, 'of a trip') && str_contains($note($french)->description, '12.5'), $note($french));
    check('customers are not', !$note($anna));
    [, $b] = api('GET', '/api/driver/configuration');
    check('the driver app can show it', $b['trip_commission'] == 10 && $b['trip_commission_next'] == ['percent' => 12.5, 'from' => $day], [$b['trip_commission'] ?? null, $b['trip_commission_next'] ?? null]);
    [, $html] = admin('GET', '/admin/business/setup/info/settings', [], $boss);
    check('staff see what is coming', str_contains($html, '12.5%') && str_contains($html, 'Do not change it'));

    // 2. Called off.
    admin('POST', '/admin/business/setup/info/keep-commission', [], $boss);
    app()->terminate();
    $fresh();
    check('called off, and drivers are told', TripCommission::next() === null && str_contains($note($english)->description, 'stays at 10%'), $note($english));

    // 3. The day comes.
    TripCommission::change(12.5, $day);
    $fresh();
    check('not before its day', TripCommission::tick() === false && TripCommission::current() === 10.0);
    $this_day = Carbon::parse($day)->addHours(2);
    Carbon::setTestNow($this_day);
    check('on its day it starts', TripCommission::tick() === true && TripCommission::current() === 12.5 && TripCommission::next() === null, TripCommission::current());
    $fresh();
    check('and stays after the cache is emptied', TripCommission::current() === 12.5);
    $ben = person('Ben');
    DB::table('user_last_locations')->update(['updated_at' => now()]);
    $second = $book($ben);
    $take($second, $french);
    check('the ride accepted before keeps 10%', $end($first) === 10.0, $end($first));
    check('the one accepted after has 12.5%', $end($second) === 12.5, $end($second));

    // 4. The first driver leaves: the promise was not to the next one.
    $third = $book(person('Cho'));
    DB::table('trip_requests')->where('id', $third->id)->update(['driver_id' => $french->id, 'commission_percent' => 10, 'commission_driver_id' => $english->id]);
    check('a trip that went to another driver has the commission of today', TripCommission::forTrip($third->fresh()) === 12.5);

    // 5. The limits.
    TripCommission::change(15, today()->toDateString());
    check('more for E-Ride never starts the same day', TripCommission::current() === 12.5 && TripCommission::next()['from'] === today()->addDay()->toDateString(), TripCommission::next());
    TripCommission::change(9, today()->toDateString());
    check('less can', TripCommission::current() === 9.0 && TripCommission::next() === null, [TripCommission::current(), TripCommission::next()]);
    $was = TripCommission::current();
    admin('POST', '/admin/business/setup/info/update-settings', ['trip_commission' => '9', 'vat_percent' => '11'], $boss);
    $fresh();
    check('saving the page without touching it changes nothing', TripCommission::current() === $was && TripCommission::next() === null && (float)get_cache('vat_percent') === 11.0);
    Carbon::setTestNow();
});
