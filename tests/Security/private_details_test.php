<?php
/*
 * A driver and a customer who meet on a trip never read each other's private details: email, birth
 * date, ID number and pictures, papers of the car, wallet, earnings. Every page both apps read is
 * asked, before, during and after a trip, and searched for them. Each one still reads their own.
 * And looking at a driver does not read all the trips they ever made. Rolled back.
 *   php tests/Security/private_details_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\TripManagement\Entities\TripRequest;

run(function () {
    Http::fake(fn() => Http::response(['routes' => [['distanceMeters' => 3000, 'duration' => '400s', 'staticDuration' => '400s', 'polyline' => ['encodedPolyline' => 'x']]], 'access_token' => 't', 'expires_in' => 3600], 200));
    app()->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, fn() => new class { public function handle($r, $n, ...$x) { return $n($r); } });
    onlyTestZones();
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    $fare = price($zone, 300, 200);
    $rider = person('Ngwe');
    $driver = driverAt('Fon', 5.961, 10.151);
    $secret = [];
    foreach (['rider' => $rider, 'driver' => $driver] as $who => $u) {
        $secret[$who] = [$who . '-secret@mail.test', 'IDNO-' . $who, 'idpicture-' . $who . '.png', 'papers-' . $who . '.pdf', 'TOKEN' . $who];
        DB::table('users')->where('id', $u->id)->update(['email' => $secret[$who][0], 'identification_number' => $secret[$who][1], 'identification_image' => json_encode([$secret[$who][2]]),
            'other_documents' => json_encode([$secret[$who][3]]), 'remember_token' => $secret[$who][4]]);
        DB::table('user_accounts')->where('user_id', $u->id)->update(['wallet_balance' => $who === 'rider' ? 987654 : 876543, 'receivable_balance' => $who === 'rider' ? 0 : 765432]);
        array_push($secret[$who], ...($who === 'rider' ? ['987654'] : ['876543', '765432', 'VIN-SECRET', 'carpapers.pdf']));
    }
    DB::table('vehicles')->where('driver_id', $driver->id)->update(['vin_number' => 'VIN-SECRET', 'documents' => json_encode(['carpapers.pdf'])]);
    $rider = $rider->fresh();
    $driver = $driver->fresh();

    $ends = ['pickup_coordinates' => '[5.96,10.15]', 'destination_coordinates' => '[5.98,10.17]', 'pickup_address' => 'A', 'destination_address' => 'B', 'type' => 'ride_request', 'ride_request_type' => 'regular'];
    [$c, $b] = api('POST', '/api/customer/ride/create', $ends + ['customer_coordinates' => '[5.96,10.15]', 'customer_request_coordinates' => '[5.96,10.15]', 'estimated_distance' => '3', 'estimated_time' => '7', 'estimated_fare' => 990, 'actual_fare' => 990,
        'payment_method' => 'cash', 'bid' => 0, 'zone_id' => $zone->id, 'vehicle_category_id' => $fare->vehicle_category_id], $rider);
    $trip = TripRequest::find($b['data']['id'] ?? null);
    check('a ride is asked', $c === 200 && $trip, $b);

    $skip = ['digital-payment', 'pay-digitally', 'deposit-pay', 'add-fund', 'logout', 'calculate-distance'];
    $pages = fn(string $side) => collect(Route::getRoutes())->filter(fn($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), "api/$side/") && !Str::contains($r->uri(), $skip))->map(fn($r) => $r->uri())->unique()->values();
    // Everything this person can read, in one text per page.
    $read = function (string $side, $me, array $others) use ($pages, $trip) {
        $asked = 0;
        $found = [];
        foreach ($pages($side) as $uri) {
            $full = '/' . preg_replace('/\{[^}]+\}/', $trip->id, $uri);
            [$code, , $response] = api('GET', $full, ['limit' => 20, 'offset' => 1, 'trip_request_id' => $trip->id, 'ride_request_id' => $trip->id, 'tripId' => $trip->id, 'status' => 'all', 'filter' => 'all_time', 'lat' => 5.96, 'lng' => 10.15, 'latitude' => 5.96, 'longitude' => 10.15, 'type' => 'ride_request'], $me);
            $asked++;
            $text = (string)$response->getContent();
            foreach ($others as $s) {
                str_contains($text, $s) && $found[$uri][] = $s;
            }
        }
        return [$asked, $found];
    };
    $look = function (string $when) use ($read, $rider, $driver, $secret) {
        [$n, $found] = $read('customer', $rider, $secret['driver']);
        check("$when: the customer never reads the driver's private details ($n pages)", $n > 60 && $found === [], $found);
        [$n, $found] = $read('driver', $driver, $secret['rider']);
        check("$when: the driver never reads the customer's ($n pages)", $n > 30 && $found === [], $found);
    };
    $look('waiting for a driver');
    [$c, $b] = api('POST', '/api/driver/ride/trip-action', ['trip_request_id' => $trip->id, 'action' => 'accepted'], $driver->fresh());
    check('the driver takes it', $c === 200, $b);
    $look('on the way');

    [, $b] = api('GET', '/api/customer/ride/details/' . $trip->id, [], $rider);
    $d = $b['data']['driver'] ?? [];
    check('the customer still sees who comes: name, phone, and the car', ($d['first_name'] ?? '') === 'Fon' && $d['phone'] === $driver->phone && array_key_exists('rating', $d) && !empty($b['data']['vehicle']) && $b['data']['vehicle']['vin_number'] === null, [$d, $b['data']['vehicle'] ?? null]);
    [, $b] = api('GET', '/api/driver/ride/details/' . $trip->id, [], $driver);
    $d = $b['data']['customer'] ?? [];
    check('the driver still sees who waits: name and phone', ($d['first_name'] ?? '') === 'Ngwe' && $d['phone'] === $rider->phone, $d);

    // Trips of long ago: added up for the driver, not read when a customer looks.
    for ($i = 0; $i < 30; $i++) {
        $old = $trip->replicate(['id', 'ref_id']);
        $old->forceFill(['id' => (string)Str::uuid(), 'ref_id' => 900000 + $i, 'driver_id' => $driver->id, 'share_token' => null, 'current_status' => COMPLETED, 'payment_status' => PAID, 'paid_fare' => 1000, 'tips' => 10])->saveQuietly();
        DB::table('trip_request_fees')->insert(['trip_request_id' => $old->id, 'admin_commission' => 100, 'created_at' => now(), 'updated_at' => now()]);
    }
    [, $b] = api('GET', '/api/driver/info', [], $driver);
    $d = $b['data'] ?? [];
    check('the driver reads their own details and earnings', $d['email'] === $secret['driver'][0] && $d['identification_number'] === $secret['driver'][1] && (float)$d['total_earning'] === 30000.0 && (float)$d['total_commission'] === 3000.0 && (float)$d['total_tips'] === 300.0 && (float)$d['trip_income'] === 26700.0
        && in_array('carpapers.pdf', (array)($d['vehicle']['documents'] ?? []), true) && (float)$d['wallet']['receivable_balance'] === 765432.0, array_intersect_key($d, array_flip(['email', 'total_earning', 'total_commission', 'total_tips', 'trip_income', 'wallet'])));
    [, $b] = api('GET', '/api/customer/info', [], $rider);
    check('and the customer theirs', ($b['data']['email'] ?? '') === $secret['rider'][0] && (float)$b['data']['wallet']['wallet_balance'] === 987654.0, $b['data'] ?? $b);
    DB::flushQueryLog();
    DB::enableQueryLog();
    api('GET', '/api/customer/ride/details/' . $trip->id, [], $rider);
    $n = count(DB::getQueryLog());
    DB::disableQueryLog();
    check("the customer's trip page asks the database little, however many trips the driver made ($n)", $n < 120, $n);

    DB::table('trip_requests')->where('id', $trip->id)->update(['current_status' => COMPLETED, 'payment_status' => PAID]);
    $look('after the trip');
});
