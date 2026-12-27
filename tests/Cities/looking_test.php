<?php
/*
 * Looking at another city before going there (Explore, hotels, buses, homes, jobs) and its
 * switches. The places brought from the map have their own test: map_places_test.php.
 * Rolled back; nothing leaves the machine. Run from anywhere: php tests/Cities/looking_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusDestination;
use Modules\MarketManagement\Entities\JobPost;
use Modules\PlaceManagement\Entities\Listing;
use Modules\PlaceManagement\Entities\Place;
use Modules\StoreManagement\Entities\Store;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\CityList;

const HERE = ['lat' => 5.96, 'lng' => 10.15];           // Bamenda
const BUEA = ['lat' => 4.155, 'lng' => 9.29];
const LIMBE = ['lat' => 4.022, 'lng' => 9.21];
const DOUALA = ['lat' => 4.048, 'lng' => 9.70];

run(function () {
    Http::fake(fn($request) => Http::response(str_contains($request->url(), 'places.googleapis') ? ['places' => []] : ['name' => 'x', 'access_token' => 't', 'expires_in' => 3600], 200));
    onlyTestZones();
    DB::table('cities')->delete();
    foreach (['stores', 'market_shops', 'job_posts', 'listings', 'places', 'bus_agencies'] as $t) {
        \Illuminate\Support\Facades\Schema::hasColumn($t, 'is_active') ? DB::table($t)->update(['is_active' => 0]) : DB::table($t)->update(['status' => 'closed']);
    }
    DB::table('tours')->update(['status' => 'draft']);
    foreach (['store_ordering_status' => STORE_SETTINGS, 'jobs_enabled' => 'job_settings', 'bus_enabled' => 'bus_settings', 'stay_status' => PLACE_SETTINGS, 'hotel_enabled' => 'hotel_settings'] as $key => $type) {
        DB::table('business_settings')->updateOrInsert(['key_name' => $key, 'settings_type' => $type], ['value' => '"1"']);
    }
    DB::table('business_settings')->where('settings_type', 'city_settings')->delete();
    \App\Lib\BusinessSettingCache::flush();
    $bamenda = testZone('Bamenda', 5.96, 10.155, 14);
    $fako = testZone('Fako', 4.09, 9.29, 16);
    CityList::seed();
    City::where('slug', 'buea')->first()->update(['zone_id' => $fako->id, 'status' => City::OPEN]);
    $id = fn(string $slug) => (int)City::where('slug', $slug)->value('id');
    price($bamenda);
    price($fako);
    $rider = person('Rider');
    $names = fn($rows, $key = 'name') => collect($rows)->pluck($key)->values()->all();
    $switch = function (string $what, bool $on) {
        updateBusinessSetting(keyName: 'look_' . $what, settingType: 'city_settings', value: $on ? '1' : '0');
        \App\Lib\BusinessSettingCache::flush();
    };
    $here = ['latitude' => HERE['lat'], 'longitude' => HERE['lng']];
    $dla = ['city' => $id('douala')] + $here;
    $place = fn(string $name, array $at, string $category = 'stay', string $type = 'hotel') => Place::create(['name' => $name, 'category' => $type, 'explore_category' => $category, 'address' => $name,
        'latitude' => $at['lat'], 'longitude' => $at['lng'], 'is_active' => 1])->fresh();
    $place('Hotel Bamenda', HERE);
    $dHotel = $place('Hotel Douala', DOUALA);
    $dFar = $place('Hotel Bonaberi', ['lat' => 4.075, 'lng' => 9.63]);
    $place('Musee de Douala', DOUALA, 'visit', 'museum');
    $place('Musee de Bamenda', HERE, 'visit', 'museum');
    $all = fn($b) => $names(array_merge($b['data']['verified'], $b['data']['nearby'], $b['data']['top_rated']));

    /* ---------------------------------------------------------------- Explore of another city */
    [$code, $b] = api('GET', '/api/customer/explore', $here, $rider);
    check('at home nothing changes: Explore Bamenda, not away', $code === 200 && $b['data']['label'] === 'Explore Bamenda' && $b['data']['away'] === false && $b['data']['home'] === null && $b['data']['travel'] === null && !array_key_exists('count', $b['data']['categories'][0]), $b['data']);
    [$code, $b] = api('GET', '/api/customer/explore', $dla, $rider);
    $c = $b['data'];
    check('from Bamenda, Explore Douala: its name, and home to go back to', $code === 200 && $c['label'] === 'Explore Douala' && $c['away'] === true && $c['city']['name'] === 'Douala' && $c['home']['name'] === 'Bamenda', $c);
    check('each kind says how many there are', collect($c['categories'])->firstWhere('key', 'stay')['count'] === 2 && collect($c['categories'])->firstWhere('key', 'pharmacy')['count'] === 0, $c['categories']);
    check('no bus yet: said with a zero', $c['travel']['departures'] === 0, $c['travel']);
    [, $b] = api('GET', '/api/customer/explore', $dla, $rider, ['X-Localization' => 'fr']);
    check('in French', $b['data']['label'] === 'Explorer Douala', $b['data']['label']);

    [$code, $b] = api('GET', '/api/customer/explore/stay', $dla, $rider);
    check('hotels of Douala only, though the person is in Bamenda', $code === 200 && collect($all($b))->sort()->values()->all() === ['Hotel Bonaberi', 'Hotel Douala'] && $b['data']['away'] === true, $all($b));
    check('distances from the centre, not 200 km', collect($b['data']['verified'])->every(fn($p) => $p['distance_km'] < 15), $names($b['data']['verified'], 'distance_km'));
    [, $b] = api('GET', '/api/customer/explore/stay', $here, $rider);
    check('at home: Bamenda\'s hotel', $all($b) === ['Hotel Bamenda'] && $b['data']['away'] === false, $all($b));
    [, $b] = api('GET', '/api/customer/explore/stay', ['city' => $id('bamenda')] + $here, $rider);
    check('one\'s own city chosen: exactly as at home', $all($b) === ['Hotel Bamenda'] && $b['data']['away'] === false && $b['data']['verified'][0]['distance_km'] < 1, $b['data']);
    foreach (['999999', 'abc', '-1', '0', '', '99999999999999999999'] as $bad) {
        [$code, $b] = api('GET', '/api/customer/explore/stay', ['city' => $bad] + $here, $rider);
        check("nonsense as a city ($bad): one's own", $code === 200 && $all($b) === ['Hotel Bamenda'], [$code, $all($b)]);
    }
    [$code, $b] = api('GET', '/api/customer/explore/stay', ['city' => ['x' => 1]] + $here, $rider);
    check('even a list', $code === 200 && $all($b) === ['Hotel Bamenda'], $code);
    foreach (['/api/customer/city', '/api/customer/listings/meta', '/api/customer/jobs/feed', '/api/customer/listings', '/api/customer/market/feed'] as $url) {
        [$code] = api('GET', $url, ['city' => ['x' => 1]] + HERE, $rider);
        check("a list as a city does not break $url", $code < 500, $code);
    }
    [$code, $b] = api('GET', '/api/customer/explore/stay', ['city' => $id('douala')], $rider);
    check('no position at all: the other city still works', $code === 200 && count($all($b)) === 2 && $b['data']['away'] === true, $b['data']);
    [$code, $b] = api('GET', '/api/customer/explore', ['city' => $id('douala'), 'latitude' => 7.9, 'longitude' => 12.4], person('Traveller'));
    check('from open country: Douala, with no way back named and no bus', $code === 200 && $b['data']['away'] === true && $b['data']['home'] === null && $b['data']['travel'] === null, $b['data']);
    [, $b] = api('GET', '/api/customer/explore/stay', ['city' => $id('garoua')] + $here, $rider);
    check('a city with nothing yet: an honest empty list', $all($b) === [] && $b['data']['enabled'] === true && $b['data']['city']['name'] === 'Garoua', $b['data']);
    [, $b] = api('GET', '/api/customer/explore/health', ['city' => $id('garoua')] + $here, $rider);
    check('every kind answers there', $b['data']['enabled'] === true && $all($b) === []);
    [, $b] = api('GET', '/api/customer/explore', ['city' => $id('buea'), 'latitude' => LIMBE['lat'], 'longitude' => LIMBE['lng']], $rider);
    check('Limbe and Buea are one place: not away', $b['data']['away'] === false, $b['data']);

    [$code, $b] = api('GET', '/api/customer/things', $dla, $rider);
    check('things to do in Douala', $code === 200 && $names($b['data']['picks']) === ['Musee de Douala'] && $b['data']['away'] === true && $b['data']['city'] === 'Douala', $b);
    [, $b] = api('GET', '/api/customer/things', $here, $rider);
    check('and at home, Bamenda\'s', $names($b['data']['picks']) === ['Musee de Bamenda'] && $b['data']['away'] === false, $b['data']);
    [$code, $b] = api('GET', '/api/customer/tours', $dla, $rider);
    check('tours of Douala: none yet, no error', $code === 200 && $b['data']['tours'] === [], $b);
    $tour = \Modules\PlaceManagement\Entities\Tour::create(['title' => 'Buea day', 'slug' => 'buea-day-' . Str::lower(Str::random(4)), 'status' => 'published', 'zone_id' => $fako->id]);
    $stop = $place('Musee de Buea', BUEA, 'visit', 'museum');
    \Modules\PlaceManagement\Entities\TourStop::create(['tour_id' => $tour->id, 'place_id' => $stop->id, 'position' => 1]);
    [$code, $b] = api('GET', '/api/customer/tours/' . $tour->id, $here, $rider);
    check('a tour far away has no ride and no fare from here', $code === 200 && $b['data']['stops'][0]['ride'] === null, $b);
    [, $b] = api('GET', '/api/customer/tours/' . $tour->id, ['latitude' => LIMBE['lat'], 'longitude' => LIMBE['lng']], $rider);
    check('from Limbe it does', ($b['data']['stops'][0]['ride']['km'] ?? 0) > 5, $b['data']['stops'][0]['ride'] ?? $b);
    [$code] = api('GET', '/api/customer/places/' . $dHotel->id . '/guide', $here, $rider);
    check('one place of another city opens', $code === 200, $code);

    /* ---------------------------------------------------------------- a partner hotel there */
    $hotel = \Modules\HotelManagement\Entities\Hotel::create(['place_id' => $dFar->id, 'name' => 'Hotel Bonaberi', 'status' => 'live', 'phone' => '+237600000001']);
    [, $b] = api('GET', '/api/customer/explore/stay', $dla, $rider);
    check('the hotel that answers in E-Ride comes first, from any distance', $names($b['data']['verified'])[0] === 'Hotel Bonaberi' && !empty($b['data']['verified'][0]['partner']), $names($b['data']['verified']));
    [$code, $b] = api('GET', '/api/customer/hotel/hotels/' . $hotel->id, $here, $rider);
    check('and it can be opened from Bamenda', $code === 200 && $b['data']['name'] === 'Hotel Bonaberi', $b);

    /* ---------------------------------------------------------------- the bus there */
    $agency = BusAgency::create(['name' => 'Bda Express', 'slug' => 'bda-' . Str::lower(Str::random(5)), 'origin_city' => 'Bamenda', 'status' => 'live', 'webhook_code' => Str::random(12), 'fapshi_ok_at' => now()]);
    $to = BusDestination::create(['agency_id' => $agency->id, 'city' => 'Douala', 'active' => true]);
    $bus = \Modules\BusManagement\Entities\BusVehicle::create(['agency_id' => $agency->id, 'registration' => 'NW 9', 'class' => 'classic', 'status' => 'ready', 'total_seats' => 30]);
    $leaves = now()->addDay()->setTime(7, 0);
    \Modules\BusManagement\Entities\BusDeparture::create(['agency_id' => $agency->id, 'destination_id' => $to->id, 'class' => 'classic', 'date' => $leaves->toDateString(), 'time' => '07:00:00', 'vehicle_id' => $bus->id, 'capacity' => 30, 'status' => 'scheduled']);
    [, $b] = api('GET', '/api/customer/explore', $dla, $rider);
    $t = $b['data']['travel'];
    check('the bus that goes there, ready to search', $t['departures'] === 1 && $t['from'] === 'Bamenda' && $t['to'] === 'Douala' && \Illuminate\Support\Carbon::parse($t['next'])->eq($leaves), $t);

    /* ---------------------------------------------------------------- homes */
    $home = fn(string $title, array $at) => Listing::create(['owner_id' => person('Owner')->id, 'type' => 'room', 'title' => $title, 'neighbourhood' => $title, 'latitude' => $at['lat'], 'longitude' => $at['lng'], 'rent' => 20000, 'rent_period' => 'month', 'units_available' => 1,
        'status' => Listing::LIVE, 'approved_at' => now(), 'last_confirmed_at' => now()]);
    $home('Nkwen', HERE);
    $home('Akwa', DOUALA);
    $home('Molyko', BUEA);
    $homes = fn(array $q) => api('GET', '/api/customer/listings', $q, $rider)[1]['data'];
    $r = $homes(['city' => $id('douala'), 'scope' => 'here'] + HERE);
    check('homes in Douala, looked at from Bamenda', $names($r['items'], 'neighbourhood') === ['Akwa'] && $r['where']['city']['name'] === 'Douala' && $r['where']['elsewhere'] === 2, $r['where']);
    $r = $homes(['scope' => 'here'] + HERE);
    check('homes at home, and two elsewhere', $names($r['items'], 'neighbourhood') === ['Nkwen'] && $r['where']['elsewhere'] === 2, $r['where']);
    [, $b] = api('GET', '/api/customer/listings/meta', ['city' => $id('douala')] + HERE, $rider);
    [, $m] = api('GET', '/api/customer/listings/meta', HERE, $rider);
    check('the neighbourhoods of the city looked at', $b['data']['neighbourhoods'] !== $m['data']['neighbourhoods'], [count($b['data']['neighbourhoods']), count($m['data']['neighbourhoods'])]);
    [$code, $b] = api('POST', '/api/customer/listing-alerts', ['type' => 'room', 'city' => $id('douala')], $rider);
    check('a home alert for Douala', $code === 200 && (int)($b['data']['city_id'] ?? 0) === $id('douala'), $b);

    /* ---------------------------------------------------------------- jobs */
    $employer = \Modules\MarketManagement\Entities\JobEmployer::create(['user_id' => person('Boss')->id, 'kind' => 'business', 'name' => 'Boss Ltd', 'status' => 'verified']);
    $job = fn(string $title, array $at) => JobPost::create(['code' => Str::lower(Str::random(8)), 'employer_id' => $employer->id, 'category' => 'sales', 'type' => 'full_time', 'title' => $title, 'description' => 'Sell.', 'pay_min' => 50000, 'pay_period' => 'month',
        'places' => 1, 'lat' => $at['lat'], 'lng' => $at['lng'], 'area_label' => $title, 'status' => JobPost::LIVE, 'live_at' => now(), 'closes_at' => now()->addDays(20)])->fresh();
    $bJob = $job('Seller Bamenda', HERE);
    $dJob = $job('Seller Douala', DOUALA);
    $job('Driver Douala', DOUALA);
    $feed = fn(array $q) => api('GET', '/api/customer/jobs/feed', $q, $rider)[1]['data'];
    $r = $feed(['scope' => 'here'] + HERE);
    check('jobs: my city, and two more elsewhere', $names($r['jobs'], 'title') === ['Seller Bamenda'] && $r['where']['elsewhere'] === 2, $r['where']);
    $r = $feed(['scope' => 'here', 'q' => 'seller'] + HERE);
    check('the same count follows a search', $names($r['jobs'], 'title') === ['Seller Bamenda'] && $r['where']['elsewhere'] === 1, $r['where']);
    $r = $feed(['scope' => 'here', 'city' => $id('douala')] + HERE);
    check('jobs in Douala', count($r['jobs']) === 2 && $r['where']['city']['name'] === 'Douala' && $r['jobs'][0]['city_name'] === 'Douala', $r['where']);
    $r = $feed(HERE);
    check('an older app: every job, mine first, no count', count($r['jobs']) === 3 && $r['jobs'][0]['title'] === 'Seller Bamenda' && $r['where']['elsewhere'] === null, $r['where']);
    api('POST', '/api/customer/jobs/jobs/' . $dJob->code . '/save', [], $rider);
    $r = $feed(['saved' => 1, 'scope' => 'here'] + HERE);
    check('a job kept in Douala stays in my list in Bamenda', $names($r['jobs'], 'title') === ['Seller Douala'], $names($r['jobs'], 'title'));
    [$code, $b] = api('POST', '/api/customer/jobs/alert', ['categories' => ['sales'], 'types' => [], 'enabled' => 1, 'city' => $id('douala')], $rider);
    $alert = \Modules\MarketManagement\Entities\JobAlert::where('user_id', $rider->id)->first();
    check('a job alert for the city one moves to', $code === 200 && $b['data']['city']['name'] === 'Douala' && $alert->matches($dJob) && !$alert->matches($bJob), $b);

    /* ---------------------------------------------------------------- choosing the city */
    Store::create(['name' => 'Kitchen Bamenda', 'slug' => 'k-' . Str::lower(Str::random(6)), 'type' => 'restaurant', 'phone' => '+237600000000', 'address' => 'x', 'latitude' => HERE['lat'], 'longitude' => HERE['lng'], 'zone_id' => $bamenda->id, 'is_open' => 1, 'offers_delivery' => 1, 'is_active' => 1]);
    [$code, $b] = api('GET', '/api/customer/cities', ['for' => 'explore'] + HERE, $rider);
    $list = $b['data']['cities'];
    check('the cities to look at: mine first, then those with most', $code === 200 && $b['data']['enabled'] && $list[0]['name'] === 'Bamenda' && $list[0]['mine'] && $list[1]['name'] === 'Douala' && $list[1]['items'] === 3 && count($list) > 30, array_slice($list, 0, 3));
    $empty = array_column(array_filter($list, fn($c) => !$c['items'] && !$c['mine']), 'name');
    check('with nothing in them yet, the big cities still come before the small towns', $empty[0] === 'Yaoundé' && array_search('Bafoussam', $empty) < array_search('Abong-Mbang', $empty), array_slice($empty, 0, 6));
    $buea = collect($list)->firstWhere('name', 'Buea');
    check('Limbe is found under Buea', in_array('Limbe', $buea['with'], true) && !collect($list)->contains('name', 'Limbe'), $buea);
    [, $b] = api('GET', '/api/customer/cities', ['for' => 'homes'] + HERE, $rider);
    check('homes by city', collect($b['data']['cities'])->firstWhere('name', 'Douala')['items'] === 1, array_slice($b['data']['cities'], 0, 3));
    [, $b] = api('GET', '/api/customer/cities', ['for' => 'jobs'] + HERE, $rider);
    check('jobs by city', collect($b['data']['cities'])->firstWhere('name', 'Douala')['items'] === 2);
    [, $b] = api('GET', '/api/customer/cities', ['for' => 'food'] + DOUALA, $rider);
    check('food: only where a shop delivers', $names($b['data']['cities']) === ['Bamenda'] && $b['data']['home']['name'] === 'Douala', $b['data']);
    [, $b] = api('GET', '/api/customer/cities', ['for' => 'rubbish'] + HERE, $rider);
    check('anything else: the plain list, as before', isset($b['data']['cities'][0]['status']) && !isset($b['data']['home']), array_keys($b['data']));

    /* ---------------------------------------------------------------- the switches */
    [, $b] = api('GET', '/api/customer/city', HERE, $rider);
    check('the app knows what may be looked at', $b['data']['look'] === ['explore' => true, 'homes' => true, 'jobs' => true, 'food' => false], $b['data']['look'] ?? null);
    $switch('explore', false);
    $switch('jobs', false);
    $switch('homes', false);
    [, $b] = api('GET', '/api/customer/city', HERE, $rider);
    check('switched off in the admin: the app hides it', $b['data']['look'] === ['explore' => false, 'homes' => false, 'jobs' => false, 'food' => false], $b['data']['look']);
    [, $b] = api('GET', '/api/customer/explore/stay', $dla, $rider);
    check('Explore off: one\'s own city, whatever is asked', $all($b) === ['Hotel Bamenda'] && $b['data']['away'] === false, $all($b));
    $r = $feed(['scope' => 'here', 'city' => $id('douala')] + HERE);
    check('jobs off: my city, nothing about elsewhere', $names($r['jobs'], 'title') === ['Seller Bamenda'] && $r['where']['elsewhere'] === null, $r['where']);
    $r = $homes(['scope' => 'here', 'city' => $id('douala')] + HERE);
    check('homes off: the same', $names($r['items'], 'neighbourhood') === ['Nkwen'] && $r['where']['elsewhere'] === null, $r['where']);
    [, $b] = api('GET', '/api/customer/cities', ['for' => 'jobs'] + HERE, $rider);
    check('and no cities to choose', $b['data']['enabled'] === false && $b['data']['cities'] === [], $b['data']);
    $switch('explore', true);
    $switch('jobs', true);
    $switch('homes', true);
    City::find($id('douala'))->update(['services' => ['explore' => false]]);
    [, $b] = api('GET', '/api/customer/explore/stay', $dla, $rider);
    check('Explore off in Douala alone: one\'s own city', $all($b) === ['Hotel Bamenda'], $all($b));
    [, $b] = api('GET', '/api/customer/cities', ['for' => 'explore'] + HERE, $rider);
    check('and Douala is not offered', !collect($b['data']['cities'])->contains('name', 'Douala'));
    City::find($id('douala'))->update(['services' => ['hotels' => false]]);
    [, $b] = api('GET', '/api/customer/explore/stay', $dla, $rider);
    check('hotels off in Douala: none shown', $all($b) === [], $all($b));

    $boss = person('Head Office', 'super-admin');
    [$code, $html] = admin('GET', '/admin/cities', [], $boss);
    check('the switches are on the Cities page', $code === 200 && str_contains($html, 'Looking at other cities') && str_contains($html, 'name="explore"'), $code);
    [$code] = admin('POST', '/admin/cities/setup/look', ['explore' => 1, 'homes' => 1, 'food' => 1], $boss);
    \App\Lib\BusinessSettingCache::flush();
    [, $b] = api('GET', '/api/customer/city', HERE, $rider);
    check('one switched off there', $b['data']['look'] === ['explore' => true, 'homes' => true, 'jobs' => false, 'food' => false], [$code, $b['data']['look']]);
});
