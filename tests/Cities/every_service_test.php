<?php
/*
 * Nothing breaks and nothing is out of place, wherever the person is: every list and page the two
 * apps read, asked from an open city, a town served with it, a city not open yet, a paused one, open
 * country and a phone with no position; then the services the other tests leave out, between cities
 * (parcels, house moves, emergencies, scheduled rides, a ride for somebody elsewhere, hotels, zama,
 * markets, tours) and each city's own switches.
 * Rolled back; nothing leaves the machine. Run from anywhere: php tests/Cities/every_service_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Entities\MarketVenue;
use Modules\PlaceManagement\Entities\Place;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;

const HERE = [5.96, 10.15];            // Bamenda
const BUEA = [4.155, 9.29];            // Molyko
const LIMBE = [4.022, 9.21];
const DOUALA = [4.048, 9.70];          // not open
const BAFOUSSAM = [5.4778, 10.4176];   // paused
const NOWHERE = [7.9, 12.4];

run(function () {
    Http::fake(fn($request) => Http::response(str_contains($request->url(), 'places.googleapis') ? ['places' => []] : ['name' => 'x', 'access_token' => 't', 'expires_in' => 3600], 200));
    // Two thousand requests in a minute would only meet the rate limits: not what is tested here.
    app()->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, fn() => new class {
        public function handle($request, $next, ...$limits)
        {
            return $next($request);
        }
    });
    onlyTestZones();
    DB::table('cities')->delete();
    DB::table('places')->update(['is_active' => 0]);
    foreach (['store_ordering_status' => STORE_SETTINGS, 'market_enabled' => 'market_settings', 'market_zama_enabled' => 'market_settings', 'jobs_enabled' => 'job_settings', 'bus_enabled' => 'bus_settings', 'stay_status' => PLACE_SETTINGS,
                 'move_status' => TRIP_SETTINGS, 'schedule_trip_status' => 'schedule_trip_settings', 'health_rides_enabled' => 'health_ride_settings'] as $key => $type) {
        DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => $type])->update(['value' => '"1"'])
            || DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => $type])->exists() || DB::table('business_settings')->insert(['id' => (string)Str::uuid(), 'key_name' => $key, 'settings_type' => $type, 'value' => '"1"']);
    }
    foreach (['minimum_schedule_book_time' => 1, 'minimum_schedule_book_time_type' => 'hour', 'advance_schedule_book_time' => 3, 'advance_schedule_book_time_type' => 'day'] as $key => $value) {
        DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => 'schedule_trip_settings'])->update(['value' => json_encode((string)$value)]);
    }
    \App\Lib\BusinessSettingCache::flush();
    $bamenda = testZone('Bamenda', 5.96, 10.155, 14);
    $fako = testZone('Fako', 4.09, 9.29, 16);
    $ouest = testZone('Bafoussam', 5.4778, 10.4176, 10);
    CityList::seed();
    $slug = fn(string $s) => City::where('slug', $s)->first();
    $slug('buea')->update(['zone_id' => $fako->id, 'status' => City::OPEN]);
    $slug('bafoussam')->update(['zone_id' => $ouest->id, 'status' => City::PAUSED]);
    $id = fn(string $s) => (int)$slug($s)->id;
    $truck = testCategory('truck');
    foreach ([$bamenda, $fako, $ouest] as $z) {
        price($z);
        price($z, 0, 0, $truck->id);
    }
    \Modules\ZoneManagement\Lib\Cities::all();
    $rider = person('Rider');
    $names = fn($rows, $key = 'name') => collect($rows)->pluck($key)->values()->all();
    $from = fn(array $p) => ['lat' => $p[0], 'lng' => $p[1], 'latitude' => $p[0], 'longitude' => $p[1]];

    /* ---------------------------------------------------------------- every page, from everywhere */
    // What each asks for besides the position. A page that needs a row of its own (an id) is left to its service's test.
    $needs = [
        'api/customer/bus/search' => ['from' => 'Bamenda', 'to' => 'Douala'], 'api/customer/config/place-api-autocomplete' => ['search_text' => 'market'],
        'api/driver/config/place-api-autocomplete' => ['search_text' => 'market'], 'api/customer/landmarks/start' => ['q' => 'mar'], 'api/customer/stores/search' => ['q' => 'rice'],
        'api/driver/ride/list' => ['filter' => 'all_time', 'status' => 'all'],
        'api/customer/market/tags/suggest' => ['q' => 'sho'], 'api/customer/vehicle/category' => ['service' => 'ride'],
    ];
    $skip = ['digital-payment', 'add-fund-digitally', 'pay-digitally', 'ride/payment', 'final-fare', 'stay/photo', 'channel/posinnova', 'api/Gateways', 'api/user', 'api/share', 'api/track', 'edit/{id}',
        'find-channel', 'parcel/vehicle', 'calculate-distance', 'api/driver/config/place-api-details']; // opened from a chat, a weight or a trip; the last one no app asks for
    $pages = collect(Route::getRoutes())->filter(fn($r) => in_array('GET', $r->methods(), true) && preg_match('#^api/(customer|driver)/#', $r->uri()))
        ->map(fn($r) => $r->uri())->unique()->reject(fn($u) => str_contains($u, '{') && $u !== 'api/customer/explore/{category}')->reject(fn($u) => Str::contains($u, $skip))->values();
    $driver = driverAt('Sweeper', HERE[0], HERE[1]);
    $places = ['Bamenda' => [HERE, $bamenda->id], 'Limbe, with Bamenda still on the phone' => [LIMBE, $bamenda->id], 'Buea' => [BUEA, $fako->id], 'Douala, not open' => [DOUALA, null],
        'Bafoussam, paused' => [BAFOUSSAM, null], 'open country' => [NOWHERE, null], 'no position at all' => [null, null]];
    $asked = 0;
    foreach ($places as $where => [$point, $zone]) {
        $broken = [];
        foreach ($pages as $uri) {
            foreach ($uri === 'api/customer/explore/{category}' ? ['stay', 'pharmacy', 'health', 'bus', 'homes', 'eat'] : [null] as $category) {
                foreach (['en', 'fr'] as $lang) {
                    $as = str_starts_with($uri, 'api/driver') ? $driver : $rider;
                    [$code, $body, $response] = api('GET', '/' . ($category ? str_replace('{category}', $category, $uri) : $uri), ($needs[$uri] ?? []) + ['limit' => 20, 'offset' => 1] + ($point ? $from($point) : []), $as,
                        ['X-Localization' => $lang] + ($zone ? ['zoneId' => $zone] : []));
                    $asked++;
                    if ($code >= 500 || $code === 429 || $code === 401 || $body === null) {
                        $broken["$uri $category"] = $code . ' ' . mb_substr($response->exception?->getMessage() ?? (string)$response->getContent(), 0, 160);
                    }
                }
            }
        }
        check("every page answers: $where", !$broken, array_keys($broken));
        getenv('SWEEP') && print_r($broken) && exit;
    }
    echo "     ($asked requests, {$pages->count()} pages)\n";

    /* ---------------------------------------------------------------- trips between cities, by service */
    $estimate = fn(array $a, array $b, array $more = [], ?string $lang = null) => api('POST', '/api/customer/ride/get-estimated-fare', $more + ['pickup_coordinates' => json_encode($a), 'destination_coordinates' => json_encode($b),
        'pickup_address' => 'From', 'destination_address' => 'To', 'type' => 'ride_request', 'ride_request_type' => 'regular'], $rider, $lang ? ['X-Localization' => $lang] : []);
    $near = [5.97, 10.16];
    [$code, $b] = $estimate(HERE, DOUALA);
    check('a ride to another city: said so', $code === 403 && $b['response_code'] === 'between_cities_403' && $b['data']['service'] === 'ride', $b);
    [$code, $b] = $estimate(HERE, DOUALA, ['type' => 'parcel', 'parcel_category_id' => (string)Str::uuid(), 'parcel_weight' => 1]);
    check('a parcel to another city: not "take the bus"', $code === 403 && $b['response_code'] === 'between_cities_403' && $b['data']['service'] === 'parcel' && $b['data']['bus'] === null && str_contains($b['message'], 'parcels'), $b);
    [$code, $b] = $estimate(HERE, DOUALA, ['service' => 'move']);
    check('a house move to another city: not "take the bus"', $code === 403 && $b['response_code'] === 'between_cities_403' && $b['data']['service'] === 'move' && $b['data']['bus'] === null && str_contains($b['message'], 'moves'), $b);
    [$code, $b] = $estimate(HERE, DOUALA, ['health_ride' => 1]);
    check('an emergency to another city: a hospital here, or an ambulance, never a bus', $code === 403 && $b['data']['service'] === 'emergency' && $b['data']['bus'] === null && str_contains($b['message'], 'ambulance'), $b);
    [, $b] = $estimate(HERE, DOUALA, ['service' => 'move'], 'fr');
    check('the same in French', str_contains($b['message'] ?? '', 'déménagement'), $b['message'] ?? $b);
    [$code, $b] = $estimate(HERE, $near, ['service' => 'move']);
    check('a move inside Bamenda: the trucks', $code === 200 && collect($b['data'])->pluck('vehicle_category_id')->all() === [$truck->id], $b);
    [$code, $b] = $estimate(BUEA, LIMBE);
    check('Buea to Limbe: one area, a price', $code === 200 && (float)($b['data'][0]['estimated_fare'] ?? 0) > 0, $b);
    $rider->forceFill(['city_id' => $id('douala')])->save();
    [$code, $b] = $estimate(HERE, $near);
    check('somebody in Douala may book for a person in Bamenda', $code === 200, $b);
    [$code, $b] = $estimate(HERE, $near, ['ride_request_type' => 'scheduled', 'scheduled_at' => now()->addHours(6)->toDateTimeString()]);
    check('a scheduled ride in Bamenda', $code === 200, $b);
    [$code, $b] = $estimate(DOUALA, [4.06, 9.72], ['ride_request_type' => 'scheduled', 'scheduled_at' => now()->addHours(6)->toDateTimeString()]);
    check('none in Douala yet', $code === 403 && $b['response_code'] === 'city_not_open_403', $b);
    [$code, $b] = $estimate(BAFOUSSAM, [5.485, 10.42]);
    check('Bafoussam, paused: said so', $code === 403 && str_contains($b['message'], 'paused'), $b);

    /* ---------------------------------------------------------------- emergencies: help near by only */
    $place = function (string $name, array $at, string $category) {
        Place::create(['name' => $name, 'category' => 'other', 'explore_category' => $category, 'address' => $name, 'latitude' => $at[0], 'longitude' => $at[1], 'is_active' => 1]);
        return Place::where('name', $name)->latest('id')->first();
    };
    $place('Hospital Bamenda', HERE, 'health');
    $place('Hospital Limbe', LIMBE, 'health');
    $place('Hotel Bamenda', HERE, 'stay');
    $place('Hotel Douala', DOUALA, 'stay');
    [, $b] = api('GET', '/api/customer/health-rides/places', $from(BUEA), $rider);
    check('an emergency in Buea: the hospital of Limbe, not of Bamenda', $names($b['data']['hospitals'] ?? []) === ['Hospital Limbe'], $b);

    /* ---------------------------------------------------------------- hotels */
    [, $b] = api('GET', '/api/customer/explore/stay', $from(DOUALA), $rider);
    check('hotels in Douala: Douala only', $names($b['data']['verified'] ?? []) === ['Hotel Douala'], $b);

    /* ---------------------------------------------------------------- zama and the markets */
    $shop = function (string $name, array $at) {
        $s = MarketShop::create(['user_id' => person('Seller')->id, 'kind' => MarketShop::KIND_SHOP, 'name' => $name, 'slug' => Str::slug($name) . '-' . Str::lower(Str::random(5)), 'status' => MarketShop::LIVE, 'taking_orders' => true,
            'fulfilment' => ['pickup', 'eride'], 'pay_methods' => ['momo_delivery', 'pickup'], 'pickup_lat' => $at[0], 'pickup_lng' => $at[1], 'pickup_address' => $name]);
        $i = MarketItem::create(['shop_id' => $s->id, 'code' => Str::lower(Str::random(8)), 'title' => 'Zq bag of ' . $name, 'price' => 5000, 'condition' => 'new', 'status' => MarketItem::LIVE, 'quantity' => 5, 'pickup' => true, 'category' => 'fashion']);
        $i->forceFill(['zama_open' => true, 'zama_price' => 4000])->save();
        return $s;
    };
    $shop('Bamenda Bags', HERE);
    $shop('Douala Bags', DOUALA);
    $zama = fn(array $at, array $more = []) => $names(api('GET', '/api/customer/market/zama/catalogue', $more + ['q' => 'zq bag'] + $from($at), $rider)[1]['data']['items'] ?? ['no list'], 'title');
    check('zama: the reseller\'s city first', $zama(DOUALA)[0] === 'Zq bag of Douala Bags' && $zama(HERE)[0] === 'Zq bag of Bamenda Bags' && count($zama(HERE)) === 2, [$zama(DOUALA), $zama(HERE)]);
    check('zama: only their city', $zama(HERE, ['scope' => 'here']) === ['Zq bag of Bamenda Bags'], $zama(HERE, ['scope' => 'here']));
    foreach (['Market of Bamenda' => HERE, 'Market of Douala' => DOUALA] as $n => $at) {
        MarketVenue::create(['name' => $n, 'slug' => Str::slug($n) . '-' . Str::lower(Str::random(4)), 'latitude' => $at[0], 'longitude' => $at[1], 'is_active' => true]);
    }
    [, $b] = api('GET', '/api/customer/market/venues', $from(DOUALA), $rider);
    check('markets: the nearest city first', ($names($b['data']['venues'])[0] ?? '') === 'Market of Douala', $names($b['data']['venues'] ?? []));

    /* ---------------------------------------------------------------- tours */
    $stop = $place('Museum Bamenda', HERE, 'visit');
    $tour = \Modules\PlaceManagement\Entities\Tour::create(['zone_id' => $bamenda->id, 'slug' => 'zq-tour', 'title' => 'Zq tour', 'status' => 'published', 'published_at' => now()]);
    DB::table('tour_stops')->insert(['id' => (string)Str::uuid(), 'tour_id' => \Modules\PlaceManagement\Entities\Tour::where('slug', 'zq-tour')->value('id'), 'place_id' => $stop->id, 'position' => 1]);
    $tours = fn(array $at) => $names(api('GET', '/api/customer/tours', $from($at), $rider)[1]['data']['tours'] ?? ['no list'], 'title');
    check('tours: Bamenda\'s in Bamenda, none in Buea or Douala', $tours(HERE) === ['Zq tour'] && $tours(BUEA) === [] && $tours(DOUALA) === [], [$tours(HERE), $tours(BUEA), $tours(DOUALA)]);

    /* ---------------------------------------------------------------- each switch of a city does something */
    $off = fn(string ...$s) => $slug('buea')->update(['services' => array_fill_keys($s, false)]);
    $explore = fn(array $at) => $names(api('GET', '/api/customer/explore', $from($at), $rider)[1]['data']['categories'] ?? ['no list'], 'key');
    check('before: hotels, homes and buses in Explore', !array_diff(['stay', 'homes', 'bus'], $explore(BUEA)), $explore(BUEA));
    $off('hotels', 'homes', 'bus', 'tours');
    check('switched off in Buea: gone from its Explore (Limbe too), still in Bamenda', !array_intersect(['stay', 'homes', 'bus'], array_merge($explore(BUEA), $explore(LIMBE))) && !array_diff(['stay', 'homes', 'bus'], $explore(HERE)), [$explore(LIMBE), $explore(HERE)]);
    $meta = fn(array $at) => api('GET', '/api/customer/bus/meta', $from($at), $rider)[1]['data']['enabled'] ?? null;
    check('bus booking off in Buea, on in Bamenda', $meta(BUEA) === false && $meta(HERE) === true, [$meta(BUEA), $meta(HERE)]);
    DB::table('tours')->update(['zone_id' => $fako->id, 'city_id' => $id('buea')]);
    check('tours off in Buea', $tours(BUEA) === [], $tours(BUEA));
    $slug('buea')->update(['services' => []]);
    check('and back', $tours(BUEA) === ['Zq tour'] && $meta(BUEA) === true && !array_diff(['stay', 'homes', 'bus'], $explore(BUEA)), [$tours(BUEA), $meta(BUEA)]);
    $off('emergency', 'move', 'parcel');
    [$code, $b] = $estimate(BUEA, LIMBE, ['health_ride' => 1]);
    check('emergency rides off in Buea: refused, a normal ride is offered', $code === 403 && $b['response_code'] === 'service_off_403' && str_contains($b['message'], 'Emergency'), $b);
    [$code, $b] = $estimate(BUEA, LIMBE, ['service' => 'move']);
    check('moves off in Buea: said as moves', $code === 403 && $b['response_code'] === 'service_off_403' && str_contains($b['message'], 'moves'), $b);
    [$code] = $estimate(BUEA, LIMBE);
    check('normal rides go on', $code === 200, $code);
    $slug('buea')->update(['services' => []]);
});
