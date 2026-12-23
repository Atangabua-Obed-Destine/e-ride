<?php
/*
 * Looking for a driver: the nearest first, in rounds, whatever area their phone names; silent
 * phones later or not at all; other cities and their papers; what nobody took is kept.
 * Rolled back; no push leaves the machine. Run from anywhere: php tests/Cities/search_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\TripManagement\Entities\TempTripNotification;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Lib\SearchSettings;
use Modules\TripManagement\Service\DriverSearch;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Service\DriverPresence;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;

run(function () {
    Http::fake(fn($request) => str_contains($request->url(), 'routes.googleapis') ? Http::response(['routes' => [['distanceMeters' => 4000, 'duration' => '600s', 'staticDuration' => '600s',
        'polyline' => ['encodedPolyline' => encodePolyline([[5.96, 10.15], [5.98, 10.15]])]]]]) : Http::response(['name' => 'x'], 200));
    // Only the test's own drivers and areas.
    onlyTestZones();
    DB::table('user_last_locations')->delete();
    DB::table('cities')->delete();
    DB::table('business_settings')->where('key_name', 'search_radius')->update(['value' => '"10000"']);
    \App\Lib\BusinessSettingCache::flush();
    Illuminate\Support\Facades\Cache::flush();
    $bamenda = testZone('Bamenda', 5.96, 10.155, 14);
    $dlaZone = testZone('Douala', 4.05, 9.72, 15);
    CityList::seed();
    $area = fn(string $slug) => City::where('slug', $slug)->first();
    price($bamenda);
    price($dlaZone);
    DB::table('zone_wise_default_trip_fares')->whereIn('zone_id', [$bamenda->id, $dlaZone->id])->update(['pay_timing' => 'after', 'fare_mode' => 'final']);

    check('10000 km was never meant: 15 km at most', SearchSettings::maxKm($bamenda->id) === 15.0);
    check('further and further: 2, 4, 8, 15 km', SearchSettings::steps($bamenda->id) === [2.0, 4.0, 8.0, 15.0], SearchSettings::steps($bamenda->id));
    $area('douala')->update(['settings' => ['search_km' => 6, 'search_first_km' => 1.5]]);
    check('a city has its own reach', SearchSettings::steps($dlaZone->id) === [1.5, 3.0, 6.0], SearchSettings::steps($dlaZone->id));
    check('open: both', array_column(Cities::open(), 'name') === ['Bamenda', 'Douala'] || count(Cities::open()) === 2, array_column(Cities::open(), 'name'));

    // About 111 km per degree: 0.01 is 1.1 km.
    $book = function (User $rider, float $lat, float $lng, array $over = []) use ($bamenda) {
        $ends = ['pickup_coordinates' => "[$lat,$lng]", 'destination_coordinates' => '[' . ($lat + 0.02) . ",$lng]", 'pickup_address' => 'A', 'destination_address' => 'B', 'type' => 'ride_request', 'ride_request_type' => 'regular'];
        api('POST', '/api/customer/ride/get-estimated-fare', $over + $ends, $rider, ['zoneId' => 'whatever']);
        [$code, $body] = api('POST', '/api/customer/ride/create', $over + $ends + ['customer_coordinates' => "[$lat,$lng]", 'customer_request_coordinates' => "[$lat,$lng]", 'estimated_distance' => '4', 'estimated_time' => '10', 'estimated_fare' => 99999,
                'actual_fare' => 99999, 'bid' => 0, 'vehicle_category_id' => testCategory()->id, 'zone_id' => $bamenda->id, 'payment_method' => 'fapshi', 'note' => '', 'is_female_driver_requested' => 0], $rider);
        if ($code !== 200) {
            throw new Exception('Booking failed: ' . json_encode($body));
        }
        app()->terminate(); // what is sent after the answer
        return TripRequest::where('customer_id', $rider->id)->latest('created_at')->orderByDesc('ref_id')->first();
    };
    $rung = fn(TripRequest $trip) => TempTripNotification::where('trip_request_id', $trip->id)->join('users', 'users.id', '=', 'temp_trip_notifications.user_id')->pluck('first_name')->sort()->values()->all();
    $next = function (TripRequest $trip) {
        DB::table('trip_requests')->where('id', $trip->id)->update(['search_next_at' => now()->subSecond()]);
        return app(DriverSearch::class)->tick();
    };

    /* ---------------------------------------------------------------- a small city: everybody, at once */
    driverAt('Near', 5.965, 10.150);
    driverAt('Far', 6.040, 10.150);
    driverAt('Pocket', 5.970, 10.150, 45);
    driverAt('Gone', 5.961, 10.150, 60 * 24 * 7);
    driverAt('Other city', 4.050, 9.720);
    $wrongArea = driverAt('Phone says Douala', 5.980, 10.150);
    DB::table('user_last_locations')->where('user_id', $wrongArea->id)->update(['zone_id' => $dlaZone->id]);
    $rider = person('Rider Small');
    $trip = $book($rider, 5.96, 10.15);
    check('few drivers: all of them are rung in the first round, the silent phone too', $rung($trip) === ['Far', 'Near', 'Phone says Douala', 'Pocket'], $rung($trip));
    check('not the phone silent for a week, nor another city', !array_intersect(['Gone', 'Other city'], $rung($trip)));
    check('how far it reached is on the trip, and when it goes on', $trip->search_km == 15 && $trip->search_round == 1 && $trip->search_asked == 4 && $trip->search_next_at !== null, $trip->only(['search_km', 'search_round', 'search_asked', 'search_next_at']));

    // Somebody comes online meanwhile.
    driverAt('Just online', 5.975, 10.150);
    check('the next round rings who came online, and nobody twice', $next($trip) === 1 && count(array_keys($rung($trip), 'Just online')) === 1 && count($rung($trip)) === 5, $rung($trip));
    $waited = $trip->fresh()->updated_at;
    check('rounds do not make the request look new', $waited->equalTo($trip->updated_at));
    TripRequest::whereKey($trip->id)->update(['driver_id' => $wrongArea->id, 'current_status' => ACCEPTED]);
    driverAt('Too late', 5.962, 10.150);
    check('taken: nobody else is rung', $next($trip->fresh()) === 0 && !in_array('Too late', $rung($trip), true));
    TripRequest::whereKey($trip->id)->update(['current_status' => CANCELLED]);

    /* ---------------------------------------------------------------- a big city: eight at a time */
    DB::table('user_last_locations')->delete();
    for ($i = 1; $i <= 30; $i++) {
        driverAt('D' . str_pad((string)$i, 2, '0', STR_PAD_LEFT), 5.96 + $i * 0.003, 10.15);
    }
    $trip = $book(person('Rider Big'), 5.96, 10.15);
    check('many drivers: the 8 nearest first', $rung($trip) === ['D01', 'D02', 'D03', 'D04', 'D05', 'D06', 'D07', 'D08'], $rung($trip));
    check('...found within 4 km', (float)$trip->search_km === 4.0, $trip->search_km);
    $next($trip);
    check('20 seconds later the next 8', count($rung($trip)) === 16 && in_array('D16', $rung($trip), true) && !in_array('D17', $rung($trip), true), $rung($trip));
    $next($trip);
    $next($trip);
    check('then all, up to 15 km', count($rung($trip)) === 30 && (float)$trip->fresh()->search_km === 15.0, count($rung($trip)));
    check('two runs at the same moment ring once', (function () use ($trip) {
        DB::table('trip_requests')->where('id', $trip->id)->update(['search_next_at' => now()->subSecond()]);
        return app(DriverSearch::class)->tick() + app(DriverSearch::class)->tick() === 1;
    })());

    // The list in the driver app follows the rounds.
    $list = fn(User $driver) => collect(api('GET', '/api/driver/ride/pending-ride-list', ['limit' => 50, 'offset' => 1], $driver, ['zoneId' => 'an old area'])[1]['data'] ?? [])->pluck('id')->all();
    $fresh = $book(person('Rider List'), 5.96, 10.15);
    $close = User::where('first_name', 'D02')->first();
    $away = User::where('first_name', 'D30')->first();
    check('a near driver sees it, a far one not yet', in_array((string)$fresh->id, $list($close), true) && !in_array((string)$fresh->id, $list($away), true));
    DB::table('trip_requests')->where('id', $fresh->id)->update(['search_km' => 15]);
    check('and he does once it has come that far', in_array((string)$fresh->id, $list($away), true));

    // Emergencies ring everybody.
    DB::table('business_settings')->updateOrInsert(['key_name' => 'health_rides_enabled', 'settings_type' => 'health_ride_settings'], ['id' => (string)Illuminate\Support\Str::uuid(), 'value' => '1']);
    $trip->is_health_ride = 1;
    $picked = app(DriverSearch::class)->next(tap($trip->fresh(), fn($t) => TempTripNotification::where('trip_request_id', $t->id)->delete())->forceFill(['is_health_ride' => 1, 'search_round' => 0]), 30, fn($km) => app(Modules\UserManagement\Repository\UserLastLocationRepositoryInterface::class)->getNearestDrivers(['latitude' => 5.96, 'longitude' => 10.15, 'radius' => $km]));
    check('an emergency rings everybody near at once', $picked->count() === 30, $picked->count());

    /* ---------------------------------------------------------------- nobody took it */
    foreach ([1, 2, 3] as $i) {
        $t = $book(person("Unserved $i"), 6.03, 10.24 - $i * 0.001);
        DB::table('trip_requests')->where('id', $t->id)->update(['updated_at' => now()->subMinutes(30)]);
    }
    $offline = driverAt('At home', 6.03, 10.24, 60 * 24, null, ['is_online' => 0, 'availability_status' => 'unavailable']);
    $this_ = app(DriverPresence::class);
    Illuminate\Support\Carbon::setTestNow(now()->addDay()->setTime(15, 0)); // by day, and after the trips above, whatever the hour of the run
    Illuminate\Support\Facades\Artisan::call('trip-request:cancel');
    Illuminate\Support\Carbon::setTestNow();
    check('requests nobody took are kept, with their city', DB::table('demand_gaps')->where('kind', 'no_driver')->where('city_id', Cities::find('Bamenda')['id'])->count() >= 3, DB::table('demand_gaps')->count());
    check('three close together: staff are told', DB::table('admin_notifications')->where('model', 'demand_gap')->exists());
    check('and an offline driver near there is called', DB::table('driver_details')->where('user_id', $offline->id)->value('nudged_at') !== null
        && DB::table('app_notifications')->where('user_id', $offline->id)->where('action', 'drivers_wanted')->exists());
    check('but not twice in a row', $this_->callNear(6.03, 10.24, 'Bambili') === 0);
    api('POST', '/api/customer/ride/get-estimated-fare', ['pickup_coordinates' => '[3.866,11.517]', 'destination_coordinates' => '[3.89,11.51]', 'pickup_address' => 'A', 'destination_address' => 'B', 'type' => 'ride_request', 'ride_request_type' => 'regular'], person('In Yaounde'));
    app()->terminate();
    check('a ride asked for in Yaounde is noted as "not open"', DB::table('demand_gaps')->where('kind', 'not_open')->where('city_id', Cities::find('Yaounde')['id'])->count() === 1);

    /* ---------------------------------------------------------------- silent phones, other cities */
    $silent = driverAt('Silent', 5.96, 10.15, 60 * 8);
    $busy = driverAt('Silent on a trip', 5.96, 10.15, 60 * 8);
    TripRequest::whereKey($fresh->id)->update(['driver_id' => $busy->id, 'current_status' => ONGOING]);
    $this_->dropSilent();
    check('silent for 8 hours: offline, and told', (int)DB::table('driver_details')->where('user_id', $silent->id)->value('is_online') === 0 && DB::table('app_notifications')->where('user_id', $silent->id)->where('action', 'driver_silent')->exists());
    check('never in the middle of a trip', (int)DB::table('driver_details')->where('user_id', $busy->id)->value('is_online') === 1);

    $mover = driverAt('Mover', 5.96, 10.15);
    $drive = function (float $lat, float $lng) use ($mover) {
        api('POST', '/api/user/store-live-location', ['latitude' => $lat, 'longitude' => $lng], $mover->fresh());
        app()->terminate();
        return DB::table('app_notifications')->where('user_id', $mover->id)->where('action', 'driver_city')->orderByDesc('id')->value('description');
    };
    check('arriving in Douala: told that E-Ride is open there', str_contains((string)$drive(4.05, 9.70), 'open in Douala: you get'), $drive(4.05, 9.70));
    check('told once', DB::table('app_notifications')->where('user_id', $mover->id)->where('action', 'driver_city')->count() === 1);
    check('in Yaounde: not open there', str_contains((string)$drive(3.866, 11.517), 'not open in Yaoundé'));
    $doualaTrip = $book(person('Rider Douala'), 4.05, 9.70);
    check('a visiting driver is rung where he is', (function () use ($drive, $book, $rung) {
        $drive(4.051, 9.701);
        return in_array('Mover', $rung($book(person('Rider Douala 2'), 4.05, 9.70)), true);
    })());

    $area('douala')->update(['settings' => ['search_km' => 6, 'search_first_km' => 1.5, 'visiting_drivers' => 'approval']]);
    check('a city that asks papers: closed to visitors', !DriverPresence::mayWork($mover->id, $dlaZone->id) && DriverPresence::mayWork($mover->id, $bamenda->id));
    $t = $book(person('Rider Douala 3'), 4.05, 9.70);
    check('not rung, not in the list, not able to accept', !in_array('Mover', $rung($t), true) && !in_array((string)$t->id, $list($mover->fresh()), true)
        && (api('POST', '/api/driver/ride/trip-action', ['trip_request_id' => $t->id, 'action' => 'accepted'], $mover->fresh())[1]['response_code'] ?? '') === 'city_papers_403',
        api('POST', '/api/driver/ride/trip-action', ['trip_request_id' => $t->id, 'action' => 'accepted'], $mover->fresh())[1]['response_code'] ?? null);
    DB::table('driver_city_permits')->insert(['driver_id' => $mover->id, 'city_id' => Cities::find('Douala')['id'], 'status' => 'approved']);
    check('approved: he may', DriverPresence::mayWork($mover->id, $dlaZone->id));
    DB::table('driver_city_permits')->update(['valid_until' => today()->subDay()->toDateString()]);
    check('papers expired: no more', !DriverPresence::mayWork($mover->id, $dlaZone->id));

    /* ---------------------------------------------------------------- the map before booking */
    [$code, $body] = api('GET', '/api/customer/drivers-near-me', ['latitude' => 5.96, 'longitude' => 10.15], $rider);
    check('cars near me need no area header', $code === 200 && count($body['data']) > 0 && count($body['data']) <= 40, [$code, count($body['data'] ?? [])]);

    /* ---------------------------------------------------------------- learning a city's roads */
    for ($i = 0; $i < 35; $i++) {
        $id = (string)Illuminate\Support\Str::uuid();
        DB::table('trip_requests')->insert(['id' => $id, 'ref_id' => 800000 + $i, 'zone_id' => $dlaZone->id, 'type' => RIDE_REQUEST, 'current_status' => COMPLETED, 'estimated_distance' => 5.56 * 1.5, 'estimated_fare' => 1, 'actual_fare' => 1, 'surge_percentage' => 0, 'created_at' => now()]);
        DB::table('trip_status')->insert(['trip_request_id' => $id, 'customer_id' => $rider->id, 'ongoing' => now()->subMinutes(30), 'completed' => now()]);
        DB::statement("INSERT INTO trip_request_coordinates (trip_request_id, pickup_coordinates, destination_coordinates) VALUES (?, ST_GeomFromText('POINT(9.70 4.05)', 4326), ST_GeomFromText('POINT(9.75 4.05)', 4326))", [$id]);
    }
    Illuminate\Support\Facades\Artisan::call('cities:learn');
    $learned = $area('douala');
    check("Douala learns its roads (x1.5) and speed (about 17 km/h) from 35 trips", abs($learned->route_factor - 1.5) < 0.03 && abs($learned->speed_kmh - 16.7) < 0.5, $learned->only(['route_factor', 'speed_kmh']));
    check('Bamenda, with too few, keeps what it has', $area('bamenda')->route_factor === null);

    /* ---------------------------------------------------------------- counts left behind */
    $stuck = driverAt('Stuck', 5.96, 10.15);
    DB::table('driver_details')->where('user_id', $stuck->id)->update(['ride_count' => 2, 'parcel_count' => 1, 'updated_at' => now()->subHour()]);
    $busy = driverAt('Busy', 5.96, 10.15);
    TripRequest::create(['customer_id' => person('Aboard')->id, 'driver_id' => $busy->id, 'vehicle_category_id' => testCategory()->id, 'zone_id' => $bamenda->id, 'type' => 'ride_request', 'ride_request_type' => 'regular', 'current_status' => ONGOING,
        'payment_method' => 'fapshi', 'payment_status' => 'unpaid', 'estimated_fare' => 1000, 'actual_fare' => 1000, 'estimated_distance' => 3, 'encoded_polyline' => '', 'otp' => '1234']);
    DB::table('driver_details')->where('user_id', $busy->id)->update(['ride_count' => 1, 'updated_at' => now()->subHour()]);
    $just = driverAt('Just', 5.96, 10.15);
    DB::table('driver_details')->where('user_id', $just->id)->update(['ride_count' => 1, 'updated_at' => now()]);
    app(DriverPresence::class)->healCounts();
    $counts = fn(User $u) => array_values((array)DB::table('driver_details')->where('user_id', $u->id)->first(['ride_count', 'parcel_count']));
    check('a count with no trip behind it is put back to 0', array_map('intval', $counts($stuck)) === [0, 0], $counts($stuck));
    check('a driver on a trip keeps theirs, and so does one who has just accepted', (int)$counts($busy)[0] === 1 && (int)$counts($just)[0] === 1, [$counts($busy), $counts($just)]);
});
