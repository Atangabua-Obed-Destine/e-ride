<?php
/*
 * Every service knows its city: food, Market, jobs, homes, Explore, on-duty pharmacies, buses,
 * banners, coupons, announcements; what a city that is not open yet answers; the waiting list.
 * Rolled back; no push leaves the machine. Run from anywhere: php tests/Cities/services_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusDestination;
use Modules\MarketManagement\Entities\JobPost;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\PlaceManagement\Entities\Listing;
use Modules\PlaceManagement\Entities\Place;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Lib\StoreBranches;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;
use Modules\ZoneManagement\Lib\CityWords;
use Modules\ZoneManagement\Service\CityBroadcast;
use Modules\ZoneManagement\Service\CityService;

const HERE = ['lat' => 5.96, 'lng' => 10.15];           // Bamenda
const BUEA = ['lat' => 4.155, 'lng' => 9.29];           // Molyko
const LIMBE = ['lat' => 4.022, 'lng' => 9.21];
const DOUALA = ['lat' => 4.048, 'lng' => 9.70];

run(function () {
    $pushes = [];
    Http::fake(function ($request) use (&$pushes) {
        if (str_contains($request->url(), 'fcm.googleapis')) {
            $pushes[] = $request->data()['message'] ?? json_decode($request->body(), true)['message'] ?? [];
        }
        return Http::response(str_contains($request->url(), 'places.googleapis') ? ['places' => []] : ['name' => 'x', 'access_token' => 't', 'expires_in' => 3600], 200);
    });
    onlyTestZones();
    DB::table('cities')->delete();
    foreach (['stores', 'market_shops', 'job_posts', 'listings', 'places', 'bus_agencies', 'banner_setups', 'coupon_setups'] as $t) {
        // The local database's own rows are put aside.
        \Illuminate\Support\Facades\Schema::hasColumn($t, 'is_active') ? DB::table($t)->update(['is_active' => 0]) : DB::table($t)->update(['status' => 'closed']);
    }
    foreach (['store_ordering_status' => STORE_SETTINGS, 'market_enabled' => 'market_settings', 'jobs_enabled' => 'job_settings', 'bus_enabled' => 'bus_settings', 'stay_status' => PLACE_SETTINGS] as $key => $type) {
        DB::table('business_settings')->updateOrInsert(['key_name' => $key, 'settings_type' => $type], ['value' => '"1"']);
    }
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
    $done = fn() => app()->terminate();

    /* ---------------------------------------------------------------- the city itself */
    [$code, $b] = api('GET', '/api/customer/city', HERE, $rider);
    $c = $b['data'];
    check('in Bamenda: open, with its ride area and services', $code === 200 && $c['city']['name'] === 'Bamenda' && $c['open'] && $c['zone_id'] === (string)$bamenda->id && $c['services']['ride'] && $c['services']['food'], $b);
    [, $b] = api('GET', '/api/customer/city', LIMBE, $rider, ['X-Localization' => 'fr']);
    check('in Limbe, served with Buea: open, in French', $b['data']['city']['name'] === 'Limbé', $b['data']['city']);
    check('and the ride area of Buea', $b['data']['open'] && $b['data']['zone_id'] === (string)$fako->id, $b['data']);
    [$code, $b] = api('GET', '/api/customer/city', DOUALA);
    $c = $b['data'];
    check('in Douala, not open, without a sign-in: no rides, but bus and market', $code === 200 && !$c['open'] && $c['zone_id'] === null && !$c['services']['ride'] && $c['services']['bus'] && $c['services']['market'], $c);
    check('the nearest open city is Buea', ($c['nearest_open']['name'] ?? null) === 'Buea' && $c['nearest_open']['km'] > 20 && $c['nearest_open']['km'] < 70, $c['nearest_open']);
    [$code, $b] = api('GET', '/api/customer/city', ['lat' => 7.9, 'lng' => 12.4]);
    check('in open country: an answer, not an error', $code === 200 && $b['data']['city'] === null && !$b['data']['open'] && $b['data']['services']['bus'], $b);
    [$code] = api('GET', '/api/customer/city', ['lat' => 'abc', 'lng' => 999]);
    check('nonsense is refused', $code === 403, $code);
    [, $b] = api('GET', '/api/customer/cities');
    check('every city, the open ones first', count($b['data']['cities']) > 70 && $names(array_slice($b['data']['cities'], 0, 2)) === ['Bamenda', 'Buea'], array_slice($b['data']['cities'], 0, 3));

    [$code] = api('POST', '/api/customer/city/' . $id('douala') . '/wait', []);
    check('the waiting list needs an account', $code === 401, $code);
    [$code, $b] = api('POST', '/api/customer/city/' . $id('douala') . '/wait', [], $rider);
    api('POST', '/api/customer/city/' . $id('douala') . '/wait', [], $rider);
    check('on the list, once', $code === 200 && $b['data']['waiting'] === true && DB::table('city_waitlist')->where('user_id', $rider->id)->count() === 1, $b);
    [, $b] = api('GET', '/api/customer/city', DOUALA, $rider);
    check('the app knows it', $b['data']['waiting'] === true);
    api('POST', '/api/customer/city/' . $id('douala') . '/wait', ['on' => 0], $rider);
    check('and off again', DB::table('city_waitlist')->where('user_id', $rider->id)->count() === 0);
    [$code] = api('POST', '/api/customer/city/999999/wait', [], $rider);
    check('no such city: 404', $code === 404, $code);

    /* ---------------------------------------------------------------- the place search, Google away */
    Illuminate\Support\Facades\Cache::put('google_paused:search', 1, 600);
    $find = fn(string $q) => collect(api('GET', '/api/customer/config/place-api-autocomplete', ['search_text' => $q] + HERE, $rider)[1]['data']['suggestions'] ?? ['no list'])->map(fn($s) => $s['placePrediction']['text']['text'] ?? $s)->all();
    check('a city is found by its name, or its first letters', ($find('Douala')[0] ?? '') === 'Douala, Littoral' && str_starts_with($find('Yaou')[0] ?? '', 'Yaoundé'), [$find('Douala'), $find('Yaou')]);
    check('nothing found is an empty list, so the phone clears the last one', $find('zzqqxx') === [], $find('zzqqxx'));
    [, $b] = api('GET', '/api/customer/config/place-api-details', ['placeid' => 'eride-city:' . $id('douala')], $rider);
    check('and the city has a position', round($b['data']['location']['latitude'] ?? 0, 1) === 4.0, $b);
    Illuminate\Support\Facades\Cache::forget('google_paused:search');

    /* ---------------------------------------------------------------- food */
    $store = function (string $name, array $at, string $zone, array $more = []) {
        $s = Store::create($more + ['name' => $name, 'slug' => Str::slug($name) . '-' . Str::lower(Str::random(5)), 'type' => 'restaurant', 'phone' => '+237600000000', 'address' => $name, 'latitude' => $at['lat'], 'longitude' => $at['lng'],
                'zone_id' => $zone, 'is_open' => 1, 'offers_delivery' => 1, 'is_active' => 1]);
        \Modules\StoreManagement\Entities\StoreItem::create(['store_id' => $s->id, 'name' => 'Rice of ' . $name, 'price' => 1000, 'is_available' => 1]);
        return Store::find($s->id);
    };
    $romz = $store('Kitchen Bamenda', HERE, $bamenda->id);
    $molyko = $store('Kitchen Buea', BUEA, $fako->id);
    check('a shop gets its city by itself', (int)$romz->city_id === $id('bamenda') && (int)$molyko->city_id === $id('buea'), [$romz->city_id, $molyko->city_id]);
    [, $b] = api('GET', '/api/customer/stores', HERE, $rider);
    check('food in Bamenda: only Bamenda', $names($b['data']['stores']) === ['Kitchen Bamenda'], $b['data']);
    [, $b] = api('GET', '/api/customer/stores', BUEA, $rider, ['zoneId' => $bamenda->id]);
    check('food in Buea: only Buea, whatever area the phone names', $names($b['data']['stores']) === ['Kitchen Buea'], $b['data']);
    [, $b] = api('GET', '/api/customer/stores', LIMBE, $rider);
    check('food in Limbe: a kitchen of the same area', in_array('Kitchen Buea', $names($b['data']['stores']), true) || $b['data']['stores'] === [], $b['data']);
    [, $b] = api('GET', '/api/customer/stores', DOUALA, $rider);
    check('food in Douala: none, and why', $b['data']['stores'] === [] && $b['data']['why_empty'] === 'not_open' && $b['data']['city']['name'] === 'Douala', $b['data']);
    [, $b] = api('GET', '/api/customer/stores/search', ['q' => 'rice'] + BUEA, $rider);
    check('searching a dish in Buea finds Buea kitchens only', $names(array_column($b['data']['results'], 'store')) === ['Kitchen Buea'], $b['data']);
    check('Bamenda delivers in Bamenda, not to Buea', StoreBranches::delivers($romz, 5.97, 10.16) && !StoreBranches::delivers($romz, 4.155, 9.29));
    City::find($id('buea'))->update(['settings' => ['food_max_km' => 8]]);
    check('Buea delivers up to 8 km: not to Limbe', StoreBranches::delivers($molyko, 4.16, 9.28) && !StoreBranches::delivers($molyko, LIMBE['lat'], LIMBE['lng']), Cities::km(4.155, 9.29, LIMBE['lat'], LIMBE['lng']));
    City::find($id('buea'))->update(['services' => ['food' => false]]);
    [, $b] = api('GET', '/api/customer/stores', BUEA, $rider);
    check('food switched off in Buea: said so', $b['data']['stores'] === [] && $b['data']['why_empty'] === 'off', $b['data']);
    City::find($id('buea'))->update(['services' => []]);

    /* ---------------------------------------------------------------- Market */
    $shop = function (string $name, array $at) {
        $s = MarketShop::create(['user_id' => person('Seller')->id, 'kind' => MarketShop::KIND_SHOP, 'name' => $name, 'slug' => Str::slug($name) . '-' . Str::lower(Str::random(5)), 'status' => MarketShop::LIVE, 'taking_orders' => true,
            'fulfilment' => ['pickup', 'eride'], 'pay_methods' => ['momo_delivery', 'pickup'], 'pickup_lat' => $at['lat'], 'pickup_lng' => $at['lng'], 'pickup_address' => $name]);
        $i = MarketItem::create(['shop_id' => $s->id, 'code' => Str::lower(Str::random(8)), 'title' => 'Sandals of ' . $name, 'price' => 5000, 'condition' => 'new', 'status' => MarketItem::LIVE, 'quantity' => 5, 'pickup' => true, 'eride_delivery' => true, 'category' => 'fashion']);
        return [$s, $i];
    };
    [$bShop, $bItem] = $shop('Bamenda Shop', HERE);
    [$dShop, $dItem] = $shop('Douala Shop', DOUALA);
    [, $b] = api('GET', '/api/customer/market/feed', HERE, $rider);
    check('Market: everything, Bamenda first', $names($b['data']['items'], 'title') === ['Sandals of Bamenda Shop', 'Sandals of Douala Shop'], $names($b['data']['items'], 'title'));
    check('each says its city', $b['data']['items'][1]['city_name'] === 'Douala' && $b['data']['items'][1]['other_city'] === true && $b['data']['items'][0]['other_city'] === false, $b['data']['items'][1]);
    [, $b] = api('GET', '/api/customer/market/feed', DOUALA, $rider);
    check('in Douala, Douala first', $names($b['data']['items'], 'title')[0] === 'Sandals of Douala Shop');
    [, $b] = api('GET', '/api/customer/market/feed', HERE + ['scope' => 'here'], $rider);
    check('only my city, and how many elsewhere', $names($b['data']['items'], 'title') === ['Sandals of Bamenda Shop'] && $b['data']['where']['elsewhere'] === 1, $b['data']['where']);
    [, $b] = api('GET', '/api/customer/market/feed', HERE + ['q' => 'sandals', 'scope' => 'here'], $rider);
    check('the same in a search', $names($b['data']['items'], 'title') === ['Sandals of Bamenda Shop'], $names($b['data']['items'], 'title'));

    $order = fn(MarketShop $s, MarketItem $i, array $at) => api('POST', '/api/customer/market/orders', ['shop' => $s->slug, 'lines' => [['item' => $i->code, 'qty' => 1]], 'fulfilment' => 'eride', 'pay_method' => 'momo_delivery',
        'drop_lat' => $at['lat'], 'drop_lng' => $at['lng'], 'drop_address' => 'Home'], person('Buyer'));
    [$code, $b] = $order($dShop, $dItem, DOUALA);
    check('no rider in Douala: E-Ride delivery refused when ordering', $code !== 200 && str_contains(json_encode($b), 'cannot deliver'), $b);
    [$code, $b] = $order($bShop, $bItem, DOUALA);
    check('nor from Bamenda to Douala', $code !== 200 && str_contains(json_encode($b), 'cannot deliver'), $b);
    [$code, $b] = $order($bShop, $bItem, ['lat' => 5.965, 'lng' => 10.16]);
    check('inside Bamenda it is taken', $code === 200, $b);

    /* ---------------------------------------------------------------- the assistant's search */
    $ask = fn(array $at) => json_encode(\Modules\AssistantManagement\Lib\CatalogSearch::search('sandals', $at['lat'], $at['lng'], ['market', 'food', 'jobs', 'bus', 'explore', 'hotels'], 'en', Cities::at($at['lat'], $at['lng'])), JSON_UNESCAPED_UNICODE);
    $a = $ask(DOUALA);
    check('the assistant, asked in Douala, puts Douala first', str_contains($a, 'Douala Shop') && (!str_contains($a, 'Bamenda Shop') || strpos($a, 'Douala Shop') < strpos($a, 'Bamenda Shop')), $a);

    /* ---------------------------------------------------------------- jobs */
    $employer = \Modules\MarketManagement\Entities\JobEmployer::create(['user_id' => person('Boss')->id, 'kind' => 'business', 'name' => 'Boss Ltd', 'status' => 'verified']);
    $job = function (string $title, array $at) use ($employer) {
        $j = JobPost::create(['code' => Str::lower(Str::random(8)), 'employer_id' => $employer->id, 'category' => 'sales', 'type' => 'full_time', 'title' => $title, 'description' => 'Sell.', 'pay_min' => 50000, 'pay_period' => 'month',
            'places' => 1, 'lat' => $at['lat'], 'lng' => $at['lng'], 'area_label' => $title, 'status' => JobPost::LIVE, 'live_at' => now(), 'closes_at' => now()->addDays(20)]);
        return JobPost::find($j->id);
    };
    $bJob = $job('Seller in Bamenda', HERE);
    $dJob = $job('Seller in Douala', DOUALA);
    [, $b] = api('GET', '/api/customer/jobs/feed', DOUALA, $rider);
    check('jobs: the city I am in first', $names($b['data']['jobs'], 'title')[0] === 'Seller in Douala' && count($b['data']['jobs']) === 2, $names($b['data']['jobs'] ?? [], 'title'));
    [, $b] = api('GET', '/api/customer/jobs/feed', HERE + ['scope' => 'here'], $rider);
    check('jobs: only my city', $names($b['data']['jobs'], 'title') === ['Seller in Bamenda'], $names($b['data']['jobs'] ?? [], 'title'));
    [$code] = api('POST', '/api/customer/jobs/alert', ['categories' => ['sales'], 'types' => [], 'enabled' => 1, 'city' => $id('bamenda')], $rider);
    $alert = \Modules\MarketManagement\Entities\JobAlert::where('user_id', $rider->id)->first();
    check('a job alert for Bamenda rings for Bamenda only', $code === 200 && $alert && $alert->matches($bJob) && !$alert->matches($dJob), [$code, $alert?->toArray()]);

    /* ---------------------------------------------------------------- homes */
    $home = function (string $title, array $at) {
        $l = Listing::create(['owner_id' => person('Owner')->id, 'type' => 'room', 'title' => $title, 'neighbourhood' => $title, 'latitude' => $at['lat'], 'longitude' => $at['lng'], 'rent' => 20000, 'rent_period' => 'month', 'units_available' => 1,
            'status' => Listing::LIVE, 'approved_at' => now(), 'last_confirmed_at' => now()]);
        return Listing::find($l->id);
    };
    $home('Room Nkwen', HERE);
    $home('Room Molyko', BUEA);
    [, $b] = api('GET', '/api/customer/listings', BUEA, $rider);
    check('homes: Buea first in Buea', $names($b['data']['items'], 'neighbourhood') === ['Room Molyko', 'Room Nkwen'], $names($b['data']['items'] ?? [], 'neighbourhood'));
    [, $b] = api('GET', '/api/customer/listings', LIMBE + ['scope' => 'here'], $rider);
    check('homes: Limbe and Buea are one place', $names($b['data']['items'], 'neighbourhood') === ['Room Molyko'] && $b['data']['where']['elsewhere'] === 1, $b['data']['where'] ?? $b);

    /* ---------------------------------------------------------------- Explore and pharmacies */
    $place = function (string $name, array $at, string $category = 'pharmacy') {
        Place::create(['name' => $name, 'category' => 'other', 'explore_category' => $category, 'address' => $name, 'latitude' => $at['lat'], 'longitude' => $at['lng'], 'is_active' => 1]);
        return Place::where('name', $name)->latest('id')->first();
    };
    $pB = $place('Pharmacy Bamenda', HERE);
    $pD = $place('Pharmacy Douala', DOUALA);
    $places = app(\Modules\PlaceManagement\Service\Interfaces\PlaceServiceInterface::class);
    $places->setOnDuty([$pB->id], now()->subHour()->toDateTimeString(), now()->addDay()->toDateTimeString(), Cities::find('Bamenda'));
    $places->setOnDuty([$pD->id], now()->subHour()->toDateTimeString(), now()->addDay()->toDateTimeString(), Cities::find('Douala'));
    check('the rota of Douala leaves Bamenda\'s alone', $pB->fresh()->on_duty_until !== null && $pD->fresh()->on_duty_until !== null);
    $places->setOnDuty([], now()->toDateTimeString(), now()->addDay()->toDateTimeString(), Cities::find('Douala'));
    check('Douala emptied: Bamenda still on duty', $pB->fresh()->on_duty_until !== null && $pD->fresh()->on_duty_until === null, [$pB->fresh()->on_duty_until, $pD->fresh()->on_duty_until]);
    [$code, $b] = api('GET', '/api/customer/explore/pharmacy', ['latitude' => DOUALA['lat'], 'longitude' => DOUALA['lng']], $rider);
    $seen = json_encode($b, JSON_UNESCAPED_UNICODE);
    check('in Douala, no Bamenda pharmacy', $code === 200 && str_contains($seen, 'Pharmacy Douala') && !str_contains($seen, 'Pharmacy Bamenda'), $b);
    [, $b] = api('GET', '/api/customer/explore', ['latitude' => DOUALA['lat'], 'longitude' => DOUALA['lng']], $rider);
    check('it is called "Explore Douala" there', ($b['data']['label'] ?? '') === 'Explore Douala', $b['data']['label'] ?? $b);

    /* ---------------------------------------------------------------- vehicle names */
    $localeWas = app()->getLocale();
    app()->setLocale('fr');
    $vehicleNames = array_map([\Modules\VehicleManagement\Lib\VehicleNames::class, 'of'], ['Normal Bike', 'Comfort Car', 'My own name']);
    app()->setLocale('en');
    check('vehicle types in French; a name without French stays as typed; English untouched', $vehicleNames === ['Moto', 'Voiture confort', 'My own name'] && \Modules\VehicleManagement\Lib\VehicleNames::of('Normal Bike') === 'Normal Bike', $vehicleNames);
    app()->setLocale($localeWas);

    /* ---------------------------------------------------------------- buses */
    $agency = function (string $name, string $city, array $to) {
        $a = BusAgency::create(['name' => $name, 'slug' => Str::slug($name) . Str::lower(Str::random(4)), 'origin_city' => $city, 'status' => 'live', 'webhook_code' => Str::random(12), 'fapshi_ok_at' => now()]);
        foreach ($to as $t) {
            BusDestination::create(['agency_id' => $a->id, 'city' => $t, 'active' => true]);
        }
        return BusAgency::find($a->id);
    };
    $yde = $agency('Yde Express', 'Yaounde', ['Bamenda', 'DOUALA']);
    $bda = $agency('Bda Express', 'Bamenda', ['Yaoundé', 'Buea']);
    check('one spelling: Yaoundé, Douala', $yde->origin_city === 'Yaoundé' && BusDestination::where('agency_id', $yde->id)->pluck('city')->sort()->values()->all() === ['Bamenda', 'Douala'], [$yde->origin_city, BusDestination::where('agency_id', $yde->id)->pluck('city')]);
    [, $b] = api('GET', '/api/customer/bus/meta', DOUALA, $rider);
    check('in Douala, the bus starts from the nearest city with buses', ($b['data']['from_default'] ?? null) !== null && ($b['data']['my_city'] ?? null) !== null, $b['data'] ?? $b);
    [, $b] = api('GET', '/api/customer/bus/meta', HERE, $rider);
    check('in Bamenda, from Bamenda', ($b['data']['from_default'] ?? null) === 'Bamenda', $b['data'] ?? $b);
    $to = $bda->destinations()->where('city', 'Buea')->first();
    $bus = \Modules\BusManagement\Entities\BusVehicle::create(['agency_id' => $bda->id, 'registration' => 'NW 1', 'class' => 'classic', 'status' => 'ready', 'total_seats' => 30]);
    $leave = fn(\Illuminate\Support\Carbon $at) => \Modules\BusManagement\Entities\BusDeparture::create(['agency_id' => $bda->id, 'destination_id' => $to->id, 'class' => 'classic',
        'date' => $at->toDateString(), 'time' => $at->format('H:i:s'), 'vehicle_id' => $bus->id, 'capacity' => 30, 'status' => 'scheduled']);
    $row = function () use ($rider) {
        [, $b] = api('GET', '/api/customer/bus/meta', HERE, $rider);
        return collect(collect($b['data']['routes'] ?? [])->firstWhere('from', 'Bamenda')['to'] ?? [])->firstWhere('city', 'Buea');
    };
    $leave(now()->subMinutes(2));
    check('a bus that already left is not counted, and there is no next one', ($r = $row()) && $r['departures'] === 0 && $r['next_at'] === null, $r);
    $leave(now()->addDays(3)->setTime(9, 0));
    $leave($soon = now()->addDay()->setTime(6, 0));
    check('the next bus is the soonest one still to leave', ($r = $row()) && $r['departures'] === 2 && \Illuminate\Support\Carbon::parse($r['next_at'])->eq($soon), $r);
    check('"yde" and "Yaounde" find the same agency', BusAgency::query()->leavesFrom('yde')->pluck('name')->all() === ['Yde Express'] && BusAgency::query()->leavesFrom('Yaounde')->count() === 1);

    /* ---------------------------------------------------------------- banners, coupons, announcements */
    $banner = fn(string $name, ?array $cities) => \Modules\PromotionManagement\Entities\BannerSetup::create(['name' => $name, 'description' => 'x', 'time_period' => 'all_time', 'redirect_link' => 'x', 'image' => 'x.png', 'is_active' => 1, 'cities' => $cities]);
    $banner('Everywhere', null);
    $banner('Bamenda only', [$id('bamenda')]);
    $banner('Buea only', [$id('buea')]);
    $list = function (array $at) use ($rider, $names) {
        [, $b] = api('GET', '/api/customer/banner/list', $at + ['limit' => 20, 'offset' => 1], $rider);
        return collect($names($b['data'] ?? []))->sort()->values()->all();
    };
    check('a banner for Buea shows in Limbe, not in Bamenda', $list(LIMBE) === ['Buea only', 'Everywhere'] && $list(HERE) === ['Bamenda only', 'Everywhere'], [$list(LIMBE), $list(HERE)]);
    check('and none of them in Douala', $list(DOUALA) === ['Everywhere'], $list(DOUALA));

    $coupon = function (string $code, ?string $zone) {
        \Modules\PromotionManagement\Entities\CouponSetup::create(['name' => $code, 'description' => 'x', 'zone_coupon_type' => $zone ? 'custom' : ALL, 'customer_level_coupon_type' => ALL, 'customer_coupon_type' => ALL, 'category_coupon_type' => ['all'], 'min_trip_amount' => 0,
            'coupon' => 100, 'amount_type' => 'amount', 'coupon_type' => 'default', 'coupon_code' => $code, 'limit' => 5, 'start_date' => now()->subDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(), 'is_active' => 1]);
        $row = \Modules\PromotionManagement\Entities\CouponSetup::where('coupon_code', $code)->first();
        if ($zone) {
            $row->zones()->attach($zone);
        }
    };
    $coupon('ALLOVER', null);
    $coupon('FAKO', $fako->id);
    $codes = function (array $at) use ($rider) {
        [, $b] = api('GET', '/api/customer/coupon/list', $at + ['limit' => 20, 'offset' => 1], $rider);
        return collect($b['data'] ?? [])->pluck('coupon_code')->sort()->values()->all();
    };
    check('a coupon of Buea is not offered in Bamenda', $codes(HERE) === ['ALLOVER'] && $codes(BUEA) === ['ALLOVER', 'FAKO'], [$codes(HERE), $codes(BUEA)]);

    $inBuea = person('Eko', 'customer', ['fcm_token' => 'tok-buea', 'city_id' => $id('limbe')]);
    person('Ngum', 'customer', ['fcm_token' => 'tok-bda', 'city_id' => $id('bamenda')]);
    person('Driver Eko', 'driver', ['fcm_token' => 'tok-drv', 'city_id' => $id('buea')]);
    $sent = 0;
    $n = CityBroadcast::people(DB::table('users')->whereIn('city_id', Cities::together(Cities::find('Buea')))->where('user_type', 'customer'), fn() => ['Hello', 'Fako'], 'send_notification');
    check('an announcement for Buea goes to its people (Limbe too), no one else', $n === 1 && DB::table('app_notifications')->where('user_id', $inBuea->id)->where('title', 'Hello')->count() === 1, $n);
    $before = DB::table('app_notifications')->count();
    CityBroadcast::send([999999], ['customers', 'drivers'], 'Nobody', 'x');
    $done();
    check('cities that no longer exist: nobody, never the whole country', DB::table('app_notifications')->count() === $before);

    $admin = person('Head Office', 'super-admin');
    app(\Modules\ZoneManagement\Service\SafetyService::class)->pause($admin, ['zone_id' => $fako->id, 'title' => 'Flood in Buea', 'reason' => 'flood', 'ends_at' => now()->addHour()->toDateTimeString()]);
    $done();
    $told = DB::table('app_notifications')->join('users', 'users.id', '=', 'app_notifications.user_id')->where('app_notifications.type', 'safety')->pluck('users.first_name')->sort()->values()->all();
    check('a pause in Buea is told in Buea and Limbe only', $told === ['Driver Eko', 'Eko'], $told);

    /* ---------------------------------------------------------------- the city opens */
    app(CityService::class)->wait(Cities::find('Douala'), $inBuea, true);
    $dla = testZone('Douala', 4.05, 9.72, 15);
    $city = City::find($id('douala'));
    app(CityService::class)->announceOpening($city);
    $done();
    check('not open yet: nobody is told', DB::table('city_waitlist')->whereNotNull('told_at')->count() === 0);
    $city->update(['zone_id' => $dla->id, 'status' => City::OPEN]);
    app(CityService::class)->announceOpening($city);
    $done();
    app(CityService::class)->announceOpening($city);
    $done();
    check('open: who waited is told, once', DB::table('app_notifications')->where('user_id', $inBuea->id)->where('action', 'city_open')->pluck('title')->all() === ['E-Ride is open in Douala'], DB::table('app_notifications')->where('user_id', $inBuea->id)->pluck('title'));

    /* ---------------------------------------------------------------- driver papers */
    $city->update(['driver_papers' => [['key' => 'qr', 'name' => 'City registration', 'required' => true]], 'settings' => ['visiting_drivers' => 'approval']]);
    $driver = driverAt('Visitor', HERE['lat'], HERE['lng']);
    [, $b] = api('GET', '/api/driver/city', DOUALA, $driver);
    check('a driver from Bamenda in Douala: papers asked, no work yet', ($b['data']['driver']['may_work'] ?? null) === false && ($b['data']['driver']['papers'][0]['key'] ?? null) === 'qr' && $b['data']['driver']['home_city'] === 'Bamenda', $b['data']['driver'] ?? $b);
    [$code] = api('POST', '/api/driver/city/' . $city->id . '/papers', [], $driver);
    check('papers without a file are refused', $code === 403, $code);
    [$code] = api('POST', '/api/driver/city/' . $city->id . '/papers', [], $rider);
    check('a customer has no papers to send', $code === 404, $code);

    /* ---------------------------------------------------------------- words on the web */
    check('public pages name the open cities', CityWords::rides(null, 'en') === 'Rides in Bamenda, Buea and Douala, now or booked ahead', CityWords::rides(null, 'en'));
    check('or the page\'s own city', CityWords::rides($id('bamenda'), 'fr') === 'Des courses à Bamenda, tout de suite ou programmées', CityWords::rides($id('bamenda'), 'fr'));
});
