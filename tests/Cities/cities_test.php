<?php
/*
 * The city foundation: which city a point or a word is in, towns served together, settings and
 * services per city, rows put in their city, positions worked out by the server.
 * Rolled back. Run from anywhere: php tests/Cities/cities_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Modules\PlaceManagement\Entities\Landmark;
use Modules\StoreManagement\Entities\Store;
use Modules\UserManagement\Entities\UserLastLocation;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Entities\Zone;
use Modules\ZoneManagement\Events\DriverChangedCity;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;
use Modules\ZoneManagement\Lib\CitySettings;
use Modules\ZoneManagement\Service\CityTagger;

run(function () {
    onlyTestZones();
    DB::table('cities')->delete();
    Cities::forget();
    check('no cities yet: nothing is claimed, everything stays on', Cities::at(5.96, 10.15) === null && CitySettings::on('ride', null) && CitySettings::get('search_km', null, 5) === 5);

    // Made before their city exists: found again later.
    $early = Landmark::create(['name' => 'Molyko Early', 'latitude' => 4.155, 'longitude' => 9.29, 'is_active' => 1]);
    $bamenda = testZone('Bamenda', 5.96, 10.155, 14);
    $added = CityList::seed();
    check('the towns are added', count($added) > 70 && City::count() === count($added), count($added));
    check('seeding again adds nothing', CityList::seed() === []);
    $b = Cities::find('Bamenda');
    check('the city standing in the ride area is open and has it', $b['status'] === City::OPEN && $b['zone_id'] === (string)$bamenda->id, $b);
    check('only that one is open', array_column(Cities::open(), 'name') === ['Bamenda'], array_column(Cities::open(), 'name'));

    /* ---------------------------------------------------------------- points */
    foreach ([['Hospital Roundabout', 5.9597, 10.1460, 'Bamenda'], ['Bambili, inside the area', 6.03, 10.26, 'Bamenda'], ['Molyko', 4.1550, 9.2900, 'Buea'], ['Down Beach', 4.0060, 9.2140, 'Limbe'],
                 ['Tiko airfield', 4.0790, 9.3600, 'Tiko'], ['Akwa', 4.0480, 9.6980, 'Douala'], ['Bonaberi', 4.0780, 9.6650, 'Douala'], ['Bastos', 3.8930, 11.5100, 'Yaoundé'], ['Bafoussam market', 5.4780, 10.4180, 'Bafoussam']] as [$what, $lat, $lng, $city]) {
        check("$what is in $city", (Cities::at($lat, $lng)['name'] ?? null) === $city, Cities::at($lat, $lng)['name'] ?? null);
    }
    check('open country is in no city', Cities::at(7.9, 12.4) === null, Cities::at(7.9, 12.4)['name'] ?? null);
    check('nonsense is in no city', Cities::at(null, null) === null && Cities::at('abc', '9') === null && Cities::at(0, 0) === null);

    /* ---------------------------------------------------------------- words */
    foreach (['Yaounde' => 'Yaoundé', 'Yaoundé' => 'Yaoundé', 'YDE' => 'Yaoundé', 'dla' => 'Douala', 'Douala Bonabéri' => 'Douala', 'Douala Bali' => 'Douala', 'Bali' => 'Bali', 'Buéa' => 'Buea', 'hotel in Limbé' => 'Limbe',
                 'Commercial Avenue, Bamenda' => 'Bamenda', 'Ngaoundéré' => 'Ngaoundéré', 'kye ossi' => 'Kyé-Ossi', 'bus to douala tomorrow' => 'Douala'] as $text => $city) {
        check("\"$text\" is $city", (Cities::find($text)['name'] ?? null) === $city, Cities::find($text)['name'] ?? null);
    }
    foreach (['', null, 'Nkwen', 'embali', 'a dress'] as $text) {
        check('"' . $text . '" is no city', Cities::find($text) === null, Cities::find($text)['name'] ?? null);
    }

    /* ---------------------------------------------------------------- served together */
    $fako = testZone('Fako', 4.09, 9.29, 16);
    City::where('slug', 'buea')->first()->update(['zone_id' => $fako->id, 'status' => City::OPEN, 'settings' => ['search_km' => 4, 'support_phone' => '+237 6 11'], 'services' => ['tours' => false]]);
    $limbe = Cities::find('Limbe');
    check('Limbe is served with Buea: open, same area', $limbe['status'] === City::OPEN && $limbe['zone_id'] === (string)$fako->id && Cities::area($limbe)['name'] === 'Buea', $limbe);
    check('but keeps its name', Cities::label($limbe) === 'Limbe' && Cities::label($limbe, 'fr') === 'Limbé');
    check('"my city" in Limbe is Buea, Limbe, Tiko and Mutengene', collect(Cities::together($limbe))->map(fn($id) => Cities::get($id)['name'])->sort()->values()->all() === ['Buea', 'Limbe', 'Mutengene', 'Tiko']);
    check('Limbe takes the settings of its city', CitySettings::get('search_km', $limbe, 9) === 4 && CitySettings::get('search_km', Cities::find('Douala'), 9) === 9);
    check('a service off in Buea is off in Limbe, on in Bamenda', !CitySettings::on('tours', $limbe) && CitySettings::on('tours', $b));

    /* ---------------------------------------------------------------- services where E-Ride is not open */
    $douala = Cities::find('Douala');
    check('Douala, not open: no rides or food, but buses, market, jobs and hotels', !CitySettings::on('ride', $douala) && !CitySettings::on('food', $douala)
        && CitySettings::on('bus', $douala) && CitySettings::on('market', $douala) && CitySettings::on('jobs', $douala) && CitySettings::on('hotels', $douala));
    check('open country: the same', !CitySettings::on('ride', null) && CitySettings::on('bus', null));
    $dla = testZone('Douala', 4.05, 9.72, 15);
    City::where('slug', 'douala')->first()->update(['zone_id' => $dla->id, 'status' => City::PREPARING]);
    $douala = Cities::find('Douala');
    check('being prepared: rides for testers only', !CitySettings::on('ride', $douala) && CitySettings::on('ride', $douala, true));

    /* ---------------------------------------------------------------- overlapping areas, always the same answer */
    $small = testZone('Small in Douala', 4.05, 9.72, 2);
    check('a point in two areas is in the smaller one', Cities::zoneAt(4.05, 9.72)['id'] === (string)$small->id && Cities::zoneAt(4.10, 9.72)['id'] === (string)$dla->id);
    $small->delete();
    check('an area removed is forgotten at once', Cities::zoneAt(4.05, 9.72)['id'] === (string)$dla->id);
    $dla->update(['is_active' => 0]);
    check('an area switched off serves nobody', Cities::zoneAt(4.05, 9.72) === null && (Cities::at(4.05, 9.72)['name'] ?? '') === 'Douala');
    $dla->update(['is_active' => 1]);

    /* ---------------------------------------------------------------- rows */
    app(CityTagger::class)->run();
    $early->refresh();
    check('a landmark made before its city existed is now in Buea and its area', $early->city_id === $limbe['area_id'] && $early->zone_id === (string)$fako->id, $early->only(['city_id', 'zone_id']));
    $new = Landmark::create(['name' => 'Ndokoti', 'latitude' => 4.0470, 'longitude' => 9.7420, 'is_active' => 1]);
    check('a new row gets its city by itself', $new->city_id === $douala['id'], $new->city_id);
    $new->update(['latitude' => 5.9597, 'longitude' => 10.1460]);
    check('and another one when it moves', $new->city_id === $b['id'], $new->city_id);
    $near = Landmark::inCity($limbe)->pluck('name')->all();
    check('"in my city" finds the whole area', in_array('Molyko Early', $near, true) && !in_array('Ndokoti', $near, true), $near);
    $order = Landmark::whereIn('id', [$early->id, $new->id])->cityFirst($b)->pluck('name')->all();
    check('"my city first" puts it first', $order === ['Ndokoti', 'Molyko Early'], $order);

    $agency = new Modules\BusManagement\Entities\BusAgency(['name' => 'T', 'slug' => 't-' . uniqid(), 'origin_city' => 'Yaoundé', 'lat' => 4.05, 'lng' => 9.7, 'webhook_code' => uniqid(), 'status' => 'setup', 'commission_app_pct' => 5, 'commission_counter_pct' => 1]);
    $agency->placeInCity();
    check('a bus agency is where it leaves from, wherever its office is', $agency->city_id === Cities::find('yaounde')['id'], $agency->city_id);

    /* ---------------------------------------------------------------- landmarks in the search */
    $mark = fn(string $name, float $lat, float $lng, int $uses = 0) => Landmark::create(['name' => $name, 'latitude' => $lat, 'longitude' => $lng, 'is_active' => 1, 'uses' => $uses]);
    $mark('Zentral Market', 5.9640, 10.1500, 900);
    $mark('Zentral Market', 4.1560, 9.2350);
    $mark('Zentral Market', 4.0480, 9.7000, 50);
    $names = fn(array $list) => array_map(fn($s) => $s['placePrediction']['text']['text'], $list);
    $service = app(Modules\PlaceManagement\Service\LandmarkService::class);
    $list = $service->suggestions('zentral market', null, Cities::find('Buea'), 4.1570, 9.2310, true);
    check("in Buea, Buea's market comes first; the others say where they are", $names($list)[0] === 'Zentral Market' && $list[0]['placePrediction']['distanceMeters'] < 1000
        && in_array('Zentral Market, Bamenda', $names($list), true) && in_array('Zentral Market, Douala', $names($list), true), $names($list));
    $list = $service->suggestions('zentral market douala', null, Cities::find('Buea'), 4.1570, 9.2310, true);
    check('"... market douala" typed in Buea finds the one in Douala first', $list && $list[0]['placePrediction']['distanceMeters'] > 40000 && $list[0]['placePrediction']['distanceMeters'] < 70000, $names($list));
    $said = fn(string $q) => collect($service->suggestions($q, null, Cities::find('Bamenda'), 5.96, 10.15, true))->map(fn($s) => $s['placePrediction']['structuredFormat']['mainText']['text'])->all();
    \Modules\PlaceManagement\Entities\Landmark::create(['name' => 'Abakwa Travels', 'latitude' => 5.95, 'longitude' => 10.15, 'is_active' => 1]);
    check('a place we do not know in Douala opens Douala, not a namesake in Bamenda', $said('akwa douala') === ['Douala'], $said('akwa douala'));
    check('one slip in the name of the city is forgiven', $said('doula') === ['Douala'] && ($said('yaunde')[0] ?? '') === 'Yaoundé', [$said('doula'), $said('yaunde')]);
    $list = $service->suggestions('zentral', null, null, null, null, true);
    check('without a city: all, most used first, as before', count($list) === 3 && $names($list)[0] === 'Zentral Market, Bamenda', $names($list));
    check('no landmark near: the city names the place', str_starts_with($service->addressNear(3.893, 11.51, 'fr')['results'][0]['formatted_address'], 'Yaoundé'), $service->addressNear(3.893, 11.51, 'fr'));
    foreach ([[4.0, null, 4.0], [null, 30.0, null]] as [$factor, $speed]) {
        City::where('slug', 'douala')->first()->update(['route_factor' => $factor, 'speed_kmh' => $speed]);
        Illuminate\Support\Facades\Http::fake(fn() => Illuminate\Support\Facades\Http::response([], 403));
        $r = estimatedRoute([4.05, 9.70], [4.06, 9.75]);
        $straight = Cities::km(4.05, 9.70, 4.06, 9.75);
        check("Douala's own road factor and speed are used", abs($r['distance_m'] / 1000 - $straight * ($factor ?? 1.36)) < 0.05 && abs($r['duration_sec'] - $r['distance_m'] / 1000 / ($speed ?? 21) * 3600) < 5, $r);
    }

    /* ---------------------------------------------------------------- can this trip be made */
    $rider = person('Between Cities');
    $go = fn(array $from, array $to, $who = null, string $service = 'ride') => Modules\ZoneManagement\Lib\RideArea::trip($from[0], $from[1], $to[0], $to[1], $who ?? $rider, $service);
    $why = fn(array $r) => isset($r['problem']) ? $r['problem']->getData(true) : null;
    check('inside Bamenda: yes', ($go([5.96, 10.15], [5.99, 10.18])['zone']['id'] ?? null) === (string)$bamenda->id);
    check('Buea to Limbe: yes, one area', ($go([4.155, 9.24], [4.022, 9.205])['zone']['id'] ?? null) === (string)$fako->id);
    $far = $why($go([5.96, 10.15], [4.048, 9.698]));
    check('Bamenda to Douala: explained, with both cities, no bus yet', ($far['response_code'] ?? '') === 'between_cities_403' && $far['data']['to']['name'] === 'Douala' && $far['data']['bus']['departures'] === 0
        && str_contains($far['message'], 'Bamenda to Douala'), $far);
    $r = $why($go([4.048, 9.698], [4.06, 9.72]));
    check('inside Douala, being prepared: not open yet', ($r['response_code'] ?? '') === 'city_not_open_403' && str_contains($r['message'], 'Douala'), $r);
    $tester = person('City Tester', 'customer', ['is_test_account' => 1]);
    check('...but a tester can ride there', isset($go([4.048, 9.698], [4.06, 9.72], $tester)['zone']));
    $r = $why($go([5.96, 10.15], [5.40, 10.60]));
    check('a place outside every city: outside the area', ($r['response_code'] ?? '') === 'outside_area_403' && str_contains($r['message'], 'Bamenda'), $r);
    City::where('slug', 'bamenda')->first()->update(['services' => ['parcel' => false]]);
    check('parcels off in Bamenda: said so, rides go on', ($why($go([5.96, 10.15], [5.99, 10.18], null, 'parcel'))['response_code'] ?? '') === 'service_off_403' && isset($go([5.96, 10.15], [5.99, 10.18])['zone']));
    City::where('slug', 'bamenda')->first()->update(['services' => null, 'status' => City::PAUSED]);
    check('a paused city takes no new trip', ($why($go([5.96, 10.15], [5.99, 10.18]))['response_code'] ?? '') === 'city_not_open_403');
    City::where('slug', 'bamenda')->first()->update(['status' => City::OPEN]);
    [$code, $body] = api('GET', '/api/customer/config/get-zone-id', ['lat' => 4.048, 'lng' => 9.698], $rider);
    check('the area lookup of older apps: not served in Douala', $code === 403, $code);
    [$code, $body] = api('GET', '/api/customer/config/get-zone-id', ['lat' => 4.022, 'lng' => 9.205], $rider);
    check('...and served in Limbe', $code === 200 && $body['data']['id'] === (string)$fako->id, $code);

    // A bus from Bamenda to Douala: the ride points to it.
    DB::table('business_settings')->where('settings_type', 'like', 'bus%')->where('key_name', 'enabled')->update(['value' => '1']);

    /* ---------------------------------------------------------------- drawing an area */
    $corner = fn(float $lat, float $lng, float $d) => collect([[$lat - $d, $lng - $d], [$lat - $d, $lng + $d], [$lat + $d, $lng + $d], [$lat + $d, $lng - $d]])->map(fn($p) => '(' . $p[0] . ', ' . $p[1] . ')')->implode(',');
    $draw = function (string $name, string $text, ?int $cityId = null) {
        $request = Modules\ZoneManagement\Http\Requests\ZoneStoreUpdateRequest::create('/', 'POST', ['name' => $name, 'coordinates' => $text, 'city_id' => $cityId]);
        return Illuminate\Support\Facades\Validator::make($request->all(), $request->rules());
    };
    check('an area over Bamenda is refused, by name', str_contains((string)$draw('Copy', $corner(5.96, 10.155, 0.05))->errors()->first('coordinates'), $bamenda->name));
    check('one elsewhere is fine', $draw('Kribi', $corner(2.94, 9.91, 0.05))->passes());
    check('two corners are no area', $draw('Line', '(5, 10),(5.1, 10)')->fails() && $draw('Junk', 'hello')->fails());
    $made = app(Modules\ZoneManagement\Service\ZoneService::class)->create(['name' => 'Kribi drawn', 'coordinates' => $corner(2.94, 9.91, 0.05)]);
    check('the drawn area works at once', (Cities::zoneAt(2.95, 9.92)['name'] ?? null) === 'Kribi drawn');

    /* ---------------------------------------------------------------- positions */
    $driver = person('Moving Driver', 'driver');
    Event::fake([DriverChangedCity::class]);
    $ping = fn(array $at) => api('POST', '/api/user/store-live-location', $at + ['user_id' => $driver->id, 'type' => 'driver', 'zone_id' => (string)$bamenda->id], $driver->fresh());
    $row = fn() => UserLastLocation::where('user_id', $driver->id)->first();
    $ping(['latitude' => 5.96, 'longitude' => 10.15]);
    check('in Bamenda: Bamenda', $row()->zone_id === (string)$bamenda->id && (int)$driver->fresh()->city_id === $b['id'], $row()->toArray());
    [$code] = $ping(['latitude' => 4.048, 'longitude' => 9.698]);
    check('driven to Douala with a phone that still says Bamenda: Douala', $code === 200 && $row()->zone_id === (string)$dla->id && (int)$driver->fresh()->city_id === $douala['id'], $row()->toArray());
    Event::assertDispatched(DriverChangedCity::class, fn($e) => $e->driverId === (string)$driver->id && $e->cityId === $douala['id']);
    [$code] = api('POST', '/api/user/store-live-location', ['user_id' => $driver->id, 'type' => 'driver', 'latitude' => 4.05, 'longitude' => 9.7, 'zone_id' => ''], $driver->fresh());
    check('a phone that could not learn its area still gives its position', $code === 200 && abs((float)$row()->latitude - 4.05) < 0.0001, $code);
    $ping(['latitude' => 7.9, 'longitude' => 12.4]);
    check('on the road: no area, position kept', $row()->zone_id === null && abs((float)$row()->latitude - 7.9) < 0.0001);
    DB::table('user_last_locations')->where('user_id', $driver->id)->update(['updated_at' => now()->subHour()]);
    $ping(['latitude' => 7.9, 'longitude' => 12.4]);
    check('standing still counts as seen now', $row()->updated_at->gt(now()->subMinute()));
    $before = (float)$row()->latitude;
    $ping(['latitude' => 0, 'longitude' => 0]);
    check('0,0 (no GPS) does not move anybody to the sea', (float)$row()->latitude === $before);
});
