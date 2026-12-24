<?php
/*
 * The admin panel by city: a manager of Bamenda sees and changes Bamenda only (lists, totals,
 * exports, badges, records asked for by their id, people); head office looks at one city with the
 * picker; opening a city step by step, its prices, area, rehearsal; drivers' papers; the landmarks
 * brought from the open map.
 * Rolled back; nothing leaves the machine. Run from anywhere: php tests/Cities/managers_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\AdminModule\Entities\AdminNotification;
use Modules\AdminModule\Lib\AdminGate;
use Modules\AdminModule\Lib\BusinessPulse;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\PlaceManagement\Entities\Landmark;
use Modules\PlaceManagement\Entities\Place;
use Modules\PlaceManagement\Service\OpenMapImport;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\Role;
use Modules\UserManagement\Entities\User;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Entities\Zone;
use Modules\ZoneManagement\Lib\AdminCity;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;
use Modules\ZoneManagement\Service\CityOpening;
use Modules\ZoneManagement\Service\CityPulse;

const HERE = ['lat' => 5.96, 'lng' => 10.15];
const BUEA = ['lat' => 4.155, 'lng' => 9.29];

/** The panel in a browser: the same session from one page to the next. */
$jar = [];
function panel(string $method, string $uri, array $data = [], ?User $as = null): array
{
    global $jar;
    $start = microtime(true);
    app('auth')->forgetGuards();
    Auth::shouldUse('web'); // an app request before this one had made its own guard the default
    $as && Auth::guard('web')->setUser($as->fresh());
    $who = $as?->id ?? 'nobody';
    $response = app(Illuminate\Contracts\Http\Kernel::class)->handle(Request::create($uri, $method, $data, $jar[$who] ?? []));
    foreach ($response->headers->getCookies() as $cookie) {
        $jar[$who][$cookie->getName()] = $cookie->getValue();
    }
    AdminCity::stop();
    (new ReflectionProperty(Modules\AdminModule\Lib\AdminNav::class, 'cache'))->setValue(null, null);
    (new ReflectionProperty(Modules\AdminModule\Lib\AdminNav::class, 'badgeCache'))->setValue(null, []);
    getenv('SLOW') && microtime(true) - $start > 4 && print('     ' . round(microtime(true) - $start, 1) . " s $method $uri\n");
    return [$response->getStatusCode(), (string)$response->getContent(), $response];
}

run(function () {
    $asked = [];
    Http::fake(function ($request) use (&$asked) {
        if (str_contains($request->url(), 'overpass')) {
            $asked[] = $request->body();
            return Http::response(['elements' => [
                ['type' => 'node', 'id' => 1, 'lat' => 5.478, 'lon' => 10.418, 'tags' => ['name' => 'Marché A', 'amenity' => 'marketplace', 'name:en' => 'Market A']],
                ['type' => 'way', 'id' => 2, 'center' => ['lat' => 5.480, 'lon' => 10.420], 'tags' => ['name' => 'Hôpital Régional', 'amenity' => 'hospital', 'phone' => '+237 2 33']],
                ['type' => 'node', 'id' => 3, 'lat' => 5.479, 'lon' => 10.421, 'tags' => ['name' => 'Tamdja', 'place' => 'suburb']],
                ['type' => 'node', 'id' => 4, 'lat' => 5.4781, 'lon' => 10.4181, 'tags' => ['name' => 'Marche A', 'amenity' => 'marketplace']],
                ['type' => 'node', 'id' => 5, 'lat' => 5.482, 'lon' => 10.424, 'tags' => ['name' => 'Pharmacie du Marché', 'amenity' => 'pharmacy']],
                ['type' => 'node', 'id' => 6, 'lat' => 5.96, 'lon' => 10.15, 'tags' => ['name' => 'Bamenda Main Market', 'amenity' => 'marketplace']],
                ['type' => 'node', 'id' => 7, 'lat' => 5.47, 'lon' => 10.41, 'tags' => ['name' => '12', 'amenity' => 'school']],
            ]]);
        }
        return str_contains($request->url(), 'routes.googleapis') ? Http::response(['routes' => [['distanceMeters' => 4000, 'duration' => '600s', 'staticDuration' => '600s', 'polyline' => ['encodedPolyline' => encodePolyline([[5.96, 10.15], [5.98, 10.15]])]]]]) : Http::response(['name' => 'x', 'access_token' => 't', 'expires_in' => 3600]);
    });
    onlyTestZones();
    foreach (['cities', 'trip_requests', 'demand_gaps', 'city_waitlist', 'admin_notifications', 'user_last_locations'] as $t) {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        DB::table($t)->delete();
    }
    DB::table('landmarks')->update(['is_active' => 0]);
    $bamenda = testZone('Bamenda', 5.96, 10.155, 14);
    $fako = testZone('Fako', 4.09, 9.29, 16);
    CityList::seed();
    City::where('slug', 'buea')->first()->update(['zone_id' => $fako->id, 'status' => City::OPEN]);
    $id = fn(string $slug) => (int)City::where('slug', $slug)->value('id');
    price($bamenda, 300, 150);
    price($fako);

    $boss = User::where('user_type', 'super-admin')->first() ?? person('Head Office', 'super-admin');
    Auth::guard('web')->setUser($boss);
    $modules = ['dashboard', 'trip_management', 'user_management', 'store_management', 'place_management', 'zone_management', 'vehicle_management', 'transaction_management', 'help_and_support', 'fare_management', 'promotion_management', 'business_management', 'parcel_management'];
    $role = Role::create(['name' => 'City manager ' . uniqid(), 'modules' => $modules, 'is_active' => 1]);
    $staff = function (string $name, array $cities) use ($role, $modules) {
        $u = person($name, 'admin-employee');
        $u->forceFill(['role_id' => $role->id])->save();
        foreach ($modules as $m) {
            $u->moduleAccess()->create(['role_id' => $role->id, 'module_name' => $m, 'view' => 1, 'add' => 1, 'update' => 1, 'delete' => 1, 'log' => 1, 'export' => 1]);
        }
        foreach ($cities as $c) {
            DB::table('employee_cities')->insert(['user_id' => $u->id, 'city_id' => $c, 'created_at' => now(), 'updated_at' => now()]);
        }
        return $u->fresh();
    };
    $ngum = $staff('Ngum', [$id('bamenda')]);
    $both = $staff('Both', [$id('bamenda'), $id('buea')]);
    $office = $staff('Office', []);

    // People and things in both cities.
    $rb = person('Riderbam', 'customer', ['city_id' => $id('bamenda'), 'fcm_token' => 'tok-rb']);
    $rf = person('Riderfako', 'customer', ['city_id' => $id('limbe')]);
    $db = driverAt('Driverbam', HERE['lat'], HERE['lng']);
    $df = driverAt('Driverfako', BUEA['lat'], BUEA['lng']);
    $trip = function (User $rider, User $driver, Zone $zone, string $status = COMPLETED) {
        TripRequest::create(['customer_id' => $rider->id, 'driver_id' => $driver->id, 'vehicle_category_id' => testCategory()->id, 'zone_id' => $zone->id, 'type' => 'ride_request', 'ride_request_type' => 'regular', 'current_status' => $status,
            'payment_method' => 'fapshi', 'payment_status' => 'paid', 'estimated_fare' => 1000, 'actual_fare' => 1000, 'paid_fare' => 1000, 'estimated_distance' => 3, 'entrance' => null, 'encoded_polyline' => '', 'otp' => '1234']);
        $t = TripRequest::where('customer_id', $rider->id)->orderByRaw('ref_id + 0 DESC')->firstOrFail();
        DB::table('trip_status')->where('trip_request_id', $t->id)->exists() || DB::table('trip_status')->insert(['trip_request_id' => $t->id, 'customer_id' => $rider->id, 'driver_id' => $driver->id, 'pending' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('trip_status')->where('trip_request_id', $t->id)->update(['accepted' => now()->subMinutes(29), 'completed' => now()->subMinutes(5)]);
        DB::table('trip_requests')->where('id', $t->id)->update(['created_at' => now()->subMinutes(30)]);
        DB::table('trip_request_fees')->updateOrInsert(['trip_request_id' => $t->id], ['cancellation_fee' => 0, 'waiting_fee' => 0, 'idle_fee' => 0, 'delay_fee' => 0, 'vat_tax' => 0, 'tips' => 0, 'admin_commission' => 100, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('trip_request_coordinates')->insert(['trip_request_id' => $t->id, 'pickup_coordinates' => DB::raw('ST_GeomFromText("POINT(10.15 5.96)")'), 'destination_coordinates' => DB::raw('ST_GeomFromText("POINT(10.16 5.97)")'), 'pickup_address' => 'A', 'destination_address' => 'B', 'created_at' => now(), 'updated_at' => now()]);
        return $t;
    };
    $tb = $trip($rb, $db, $bamenda);
    $tf = $trip($rf, $df, $fako);
    $tf2 = $trip($rf, $df, $fako);
    // Somebody from Limbe rode in Bamenda once.
    $visitor = person('Visitorlim', 'customer', ['city_id' => $id('limbe')]);
    $tv = $trip($visitor, $db, $bamenda);
    $store = function (string $name, array $at, Zone $zone) {
        $s = Store::create(['name' => $name, 'slug' => Str::slug($name) . Str::lower(Str::random(4)), 'type' => 'restaurant', 'phone' => '+237600000000', 'address' => $name, 'latitude' => $at['lat'], 'longitude' => $at['lng'], 'zone_id' => $zone->id, 'is_open' => 1, 'is_active' => 1]);
        return Store::find($s->id);
    };
    $sb = $store('Kitchenbam', HERE, $bamenda);
    $sf = $store('Kitchenfako', BUEA, $fako);

    /* ---------------------------------------------------------------- lists */
    [$code, $html] = panel('GET', '/admin/trip/list/all', [], $ngum);
    check('the manager\'s trips: Bamenda only', $code === 200 && str_contains($html, (string)$tb->ref_id) && !str_contains($html, (string)$tf->ref_id), $code);
    check('a rider from another town is still named on a Bamenda trip', str_contains($html, 'Visitorlim'));
    [$code, $html] = panel('GET', '/admin/trip/list/all', [], $boss);
    check('head office: every trip', $code === 200 && str_contains($html, (string)$tb->ref_id) && str_contains($html, (string)$tf->ref_id), $code);
    [, $html] = panel('GET', '/admin/trip/list/all', [], $both);
    check('a manager of two cities: both', str_contains($html, (string)$tb->ref_id) && str_contains($html, (string)$tf->ref_id));
    [$code, $html] = panel('GET', '/admin/customer', [], $ngum);
    check('customers: those of Bamenda, and who rode there', $code === 200 && str_contains($html, 'Riderbam') && str_contains($html, 'Visitorlim') && !str_contains($html, 'Riderfako'), $code);
    [$code, $html] = panel('GET', '/admin/driver', [], $ngum);
    check('drivers of Bamenda only', $code === 200 && str_contains($html, 'Driverbam') && !str_contains($html, 'Driverfako'), $code);
    [$code, $html] = panel('GET', '/admin/stores', [], $ngum);
    check('stores of Bamenda only', $code === 200 && str_contains($html, 'Kitchenbam') && !str_contains($html, 'Kitchenfako'), $code);

    /* ---------------------------------------------------------------- one record, by its address or in a form */
    foreach (["/admin/trip/details/{$tf->id}" => 'a trip', "/admin/customer/show/{$rf->id}" => 'a customer', "/admin/driver/show/{$df->id}" => 'a driver', "/admin/stores/{$sf->id}/edit" => 'a store'] as $uri => $what) {
        [$code, $html] = panel('GET', $uri, [], $ngum);
        check("$what of Buea is not found for Bamenda's manager", in_array($code, [404, 302], true) && !str_contains($html, 'Riderfako') && !str_contains($html, 'Driverfako') && !str_contains($html, 'Kitchenfako'), $code);
    }
    foreach (["/admin/trip/details/{$tb->id}", "/admin/customer/show/{$rb->id}", "/admin/customer/show/{$visitor->id}", "/admin/driver/show/{$db->id}", "/admin/stores/{$sb->id}/edit"] as $uri) {
        [$code] = panel('GET', $uri, [], $ngum);
        check('their own opens: ' . explode('/', $uri)[2] . ' ' . explode('/', $uri)[3], $code === 200, $code);
    }
    [$code] = panel('POST', "/admin/stores/{$sf->id}/status", ['is_active' => 0], $ngum);
    check('nor changed', $code === 404 && (int)DB::table('stores')->where('id', $sf->id)->value('is_active') === 1, $code);
    [$code] = panel('GET', '/admin/customer/update-status', ['id' => $rf->id, 'status' => 0], $ngum);
    check('a person of Buea named in a form: refused', $code === 404 && (int)DB::table('users')->where('id', $rf->id)->value('is_active') === 1, $code);

    /* ---------------------------------------------------------------- what is head office's */
    foreach (['/admin/employee', '/admin/fare/trip', '/admin/zone', '/admin/promotion/banner-setup', '/admin/business/setup/info', '/admin/driver/level', '/admin/market/settings', '/admin/place-settings', '/admin/bus/settings', '/admin/revenue-share'] as $uri) {
        [$code] = panel('GET', $uri, [], $ngum);
        check("$uri stays with head office", in_array($code, [403, 404, 405], true), $code);
    }
    check('the same person without cities: head office', panel('GET', '/admin/fare/trip', [], $office)[0] === 200 && panel('GET', '/admin/zone', [], $office)[0] === 200);
    // Every page the menu offers a manager opens.
    AdminCity::start($ngum, Request::create('/admin'));
    Auth::guard('web')->setUser($ngum);
    $pages = collect(Modules\AdminModule\Lib\AdminNav::sections())->flatMap(fn($s) => $s['items'])->flatMap(fn($i) => $i['children'] ?? [$i])->pluck('url')->unique()->values();
    AdminCity::stop();
    $bad = $pages->map(fn($url) => [parse_url($url, PHP_URL_PATH) . (parse_url($url, PHP_URL_QUERY) ? '?' . parse_url($url, PHP_URL_QUERY) : ''), null])->map(fn($p) => [$p[0], panel('GET', preg_replace('#^.*?/admin#', '/admin', $p[0]), [], $ngum)[0]])->filter(fn($p) => $p[1] !== 200)->values()->all();
    check($pages->count() . ' pages in the manager\'s menu, all open', $pages->count() > 25 && $bad === [], $bad);

    /* ---------------------------------------------------------------- totals */
    AdminCity::limitTo([$id('bamenda')], true);
    $sum = TripRequest::count() . '/' . StoreOrder::count() . '/' . Store::count() . '/' . User::where('user_type', 'driver')->count();
    $pulse = collect(BusinessPulse::snapshot()['cards'])->firstWhere('key', 'rides')['metrics'][0]['week'] ?? null;
    AdminCity::stop();
    check('totals count Bamenda only', str_starts_with($sum, '2/') && str_contains($sum, '/1/'), $sum);
    check('and the business overview too', (int)$pulse === 2, $pulse);
    (new ReflectionProperty(BusinessPulse::class, 'memo'))->setValue(null, []);
    $all = collect(BusinessPulse::snapshot()['cards'])->firstWhere('key', 'rides')['metrics'][0]['week'] ?? null;
    check('head office\'s overview is not the manager\'s, kept from a minute ago', (int)$all === 4, $all);
    check('outside the panel nothing is limited', TripRequest::count() === 4);

    /* ---------------------------------------------------------------- the picker */
    panel('GET', '/admin', [], $boss);
    [$code] = panel('POST', '/admin/city/pick', ['city' => $id('buea')], $boss);
    [, $html] = panel('GET', '/admin/trip/list/all', [], $boss);
    check('head office picks Buea: its trips only', $code === 302 && str_contains($html, (string)$tf->ref_id) && !str_contains($html, (string)$tb->ref_id), $code);
    [$code] = panel('GET', "/admin/trip/details/{$tb->id}", [], $boss);
    check('a Bamenda trip it opens from a link still opens', $code === 200, $code);
    panel('POST', '/admin/city/pick', ['city' => ''], $boss);
    [, $html] = panel('GET', '/admin/trip/list/all', [], $boss);
    check('and back to every city', str_contains($html, (string)$tb->ref_id) && str_contains($html, (string)$tf->ref_id));
    panel('POST', '/admin/city/pick', ['city' => $id('buea')], $ngum);
    [, $html] = panel('GET', '/admin/trip/list/all', [], $ngum);
    check('a manager cannot pick a city that is not theirs', !str_contains($html, (string)$tf->ref_id));

    /* ---------------------------------------------------------------- the bell and SOS */
    AdminNotification::create(['model' => 'trip_request', 'model_id' => $tf->id, 'message' => 'Trip in Fako']);
    AdminNotification::create(['model' => 'store_order', 'model_id' => 'x', 'message' => 'Somewhere']);
    AdminNotification::create(['model' => 'trip_request', 'model_id' => $tb->id, 'message' => 'Trip in Bamenda']);
    check('a note knows its city', (int)AdminNotification::where('message', 'Trip in Fako')->value('city_id') === $id('buea'));
    [, $html] = panel('GET', '/admin/get-notifications', [], $ngum);
    check('the manager\'s bell: Bamenda only', str_contains($html, 'Trip in Bamenda') && !str_contains($html, 'Trip in Fako'), mb_substr($html, 0, 200));
    check('SOS rings head office and that city\'s staff', App\Lib\StaffAlert::topics($ngum)[0] === ['admin_safety_alert_city_' . $id('bamenda')] && App\Lib\StaffAlert::topics($boss)[0] === ['admin_safety_alert_notification']);

    [$code, $b] = api('POST', '/api/customer/safety-alert/store', ['trip_request_id' => $tb->id, 'lat' => '', 'lng' => ''], $rb);
    check('an SOS without a position (GPS off) is taken all the same', $code === 200 && DB::table('safety_alerts')->where('trip_request_id', $tb->id)->where('sent_by', $rb->id)->exists(), [$code, $b]);

    /* ---------------------------------------------------------------- opening Bafoussam */
    $baf = City::find($id('bafoussam'));
    $o = app(CityOpening::class);
    $green = fn() => collect($o->steps($baf->fresh()))->where('ok', true)->pluck('key')->all();
    check('nothing is ready at first', array_diff($green(), ['partners']) === [], $green());
    $no = function (callable $f): ?string {
        try {
            $f();
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
        return null;
    };
    check('so it cannot open', str_contains((string)$no(fn() => $o->move($baf, City::OPEN, 'Test')), 'Not ready'));
    [$code, $html] = panel('GET', '/admin/cities/' . $baf->id, [], $boss);
    check('its page shows what is missing', $code === 200 && str_contains($html, 'The ride area is drawn') && str_contains($html, 'Rehearsal'), $code);
    check('a manager of Bamenda does not see it', panel('GET', '/admin/cities/' . $baf->id, [], $ngum)[0] === 404 && panel('GET', '/admin/cities/' . $id('bamenda'), [], $ngum)[0] === 200);
    check('nor change any city', panel('POST', '/admin/cities/setup/' . $id('bamenda') . '/area', ['km' => 5], $ngum)[0] === 403);

    panel('POST', '/admin/cities/setup/' . $baf->id . '/area', ['km' => 6], $boss);
    $baf->refresh();
    check('an area is made around it, and it is being prepared', $baf->zone_id && $baf->status === City::PREPARING && Cities::zoneAt(5.478, 10.418)['id'] === $baf->zone_id && Cities::zoneAt(5.60, 10.42) === null, $baf->only('zone_id', 'status'));
    check('not twice', $no(fn() => $o->makeArea($baf, 6)) !== null);
    $limbe = City::find($id('limbe'));
    check('nor over another area', str_contains((string)$no(fn() => $o->makeArea(tap($limbe->replicate(['zone_id']), fn($c) => $c->parent_id = null), 6)), 'cover'), $no(fn() => $o->makeArea(tap($limbe->replicate(['zone_id']), fn($c) => $c->parent_id = null), 6)));

    panel('POST', '/admin/cities/setup/' . $baf->id . '/fares', ['from' => $id('bamenda'), 'percent' => 10], $boss);
    $fare = DB::table('trip_fares')->where('zone_id', $baf->zone_id)->where('vehicle_category_id', testCategory()->id)->first();
    check('prices copied from Bamenda, 10% more', $fare && (float)$fare->base_fare === 330.0 && (float)$fare->base_fare_per_km === 165.0, $fare);
    panel('POST', '/admin/cities/setup/' . $baf->id . '/fares', ['from' => $id('buea'), 'percent' => 0], $boss);
    check('copying again changes nothing', DB::table('trip_fares')->where('zone_id', $baf->zone_id)->count() === DB::table('trip_fares')->where('zone_id', $bamenda->id)->count());

    /* ---------------------------------------------------------------- the open map */
    [$code, $html] = panel('GET', '/admin/cities/setup/' . $baf->id . '/map', [], $boss);
    check('the map\'s places, to look at first', $code === 200 && str_contains($html, 'Hôpital Régional') && str_contains($html, 'OpenStreetMap') && !str_contains($html, 'Bamenda Main Market'), $code);
    $list = app(OpenMapImport::class)->find(Cities::get($baf->id))['list'];
    check('the same market twice on the map: once here; a name without letters: no', collect($list)->filter(fn($r) => Cities::plain($r['name']) === 'marche a')->count() === 1 && !collect($list)->contains('name', '12'), array_column($list, 'name'));
    panel('POST', '/admin/cities/setup/' . $baf->id . '/map', ['chosen' => json_encode(['n1', 'w2', 'n5']), 'names' => json_encode(['n1' => 'Marché A (grand marché)'])], $boss);
    $mark = Landmark::where('name', 'Marché A (grand marché)')->first();
    check('the chosen ones are in, with their quarter and where they come from', $mark && (int)$mark->city_id === $baf->id && $mark->source === 'osm' && $mark->area === 'Tamdja', $mark?->toArray());
    check('a hospital and a pharmacy also for emergencies', Place::where('city_id', $baf->id)->where('explore_category', 'health')->count() === 1 && Place::where('city_id', $baf->id)->where('explore_category', 'pharmacy')->count() === 1);
    // Nobody at E-Ride checked them: near the customer, without the Verified mark, until somebody does.
    $care = Place::where('city_id', $baf->id)->where('explore_category', 'health')->first();
    $look = fn() => app(\Modules\PlaceManagement\Service\PlaceService::class)->explore('health', $care->latitude, $care->longitude);
    $r = $look();
    check('a hospital from the map is near, not "verified"', collect($r['nearby'])->contains(fn($p) => $p['id'] === $care->id && $p['source'] === 'map') && !collect($r['verified'])->contains('id', $care->id), $r);
    [$code, $html] = panel('GET', '/admin/places/' . $care->id . '/edit', [], $boss);
    check('its page asks to check it', $code === 200 && str_contains($html, 'name="checked"') && str_contains($html, 'id="place-form"'), $code);
    $data = ['name' => $care->name, 'explore_category' => 'health', 'category' => $care->category, 'address' => 'Tamdja', 'latitude' => $care->latitude, 'longitude' => $care->longitude, 'is_active' => 1];
    app(\Modules\PlaceManagement\Service\PlaceService::class)->save($care, $data);
    check('a correction alone does not vouch for it', $care->fresh()->source === 'osm');
    app(\Modules\PlaceManagement\Service\PlaceService::class)->save($care, $data + ['checked' => 1]);
    $r = $look();
    check('ticked as checked: Verified', $care->fresh()->source === null && collect($r['verified'])->contains('id', $care->id), $r);
    $list = app(OpenMapImport::class)->find(Cities::get($baf->id))['list'];
    check('and not offered again', !collect($list)->contains('ref', 'w2') && count($asked) === 1, [array_column($list, 'ref'), count($asked)]);

    /* ---------------------------------------------------------------- the rest, the rehearsal, open */
    foreach (range(1, 30) as $i) {
        Landmark::create(['name' => 'Carrefour ' . $i, 'latitude' => 5.478 + ($i % 6) * 0.006, 'longitude' => 10.418 + intdiv($i, 6) * 0.006, 'is_active' => 1]);
    }
    foreach (['Pharmacie B', 'Clinique C'] as $i => $n) {
        Place::create(['name' => $n, 'category' => 'other', 'explore_category' => $i ? 'health' : 'pharmacy', 'address' => 'B', 'latitude' => 5.479, 'longitude' => 10.419, 'is_active' => 1]);
    }
    DB::table('business_settings')->updateOrInsert(['key_name' => 'business_support_phone', 'settings_type' => 'business_information'], ['value' => '"+237600"']);
    App\Lib\BusinessSettingCache::flush();
    $weight = DB::table('parcel_weights')->value('id');
    if (!DB::table('parcel_fares_parcel_weights')->where('zone_id', $baf->zone_id)->exists()) {
        $category = DB::table('parcel_categories')->value('id');
        if (!$weight) {
            $weight = (string)Str::uuid();
            DB::table('parcel_weights')->insert(['id' => $weight, 'min_weight' => 0, 'max_weight' => 5, 'is_active' => 1]);
        }
        $pf = (string)Str::uuid();
        DB::table('parcel_fares')->insert(['id' => $pf, 'zone_id' => $baf->zone_id, 'base_fare' => 300, 'base_fare_per_km' => 0, 'cancellation_fee_percent' => 0, 'min_cancellation_fee' => 0]);
        DB::table('parcel_fares_parcel_weights')->insert(['parcel_fare_id' => $pf, 'parcel_weight_id' => $weight, 'parcel_category_id' => $category, 'base_fare' => 300, 'fare_per_km' => 100, 'zone_id' => $baf->zone_id]);
    }
    // Only the test's vehicle type counts here.
    DB::table('vehicle_categories')->where('id', '!=', testCategory()->id)->update(['is_active' => 0]);
    foreach (['authorisation' => 'MINT 12/2027', 'papers' => 'none'] as $step => $note) {
        panel('POST', '/admin/cities/setup/' . $baf->id . '/say/' . $step, ['note' => $note], $boss);
    }
    DB::table('employee_cities')->insert(['user_id' => $office->id, 'city_id' => $baf->id]);
    City::find($baf->id)->update(['settings' => ['driver_target' => 2]]);
    foreach (['Un', 'Deux'] as $n) {
        driverAt($n, 5.479, 10.419);
    }
    check('all but the rehearsal is green', array_column($o->missing($baf->fresh()), 'key') === ['test'], array_map(fn($s) => [$s['key'], $s['text']], $o->missing($baf->fresh())));

    panel('POST', '/admin/cities/setup/' . $baf->id . '/rehearse', [], $boss);
    check('the page asks for a rehearsal', Modules\ZoneManagement\Console\CityRehearse::waiting()->pluck('id')->all() === [$baf->id]);
    // In the test there is one transaction already: walk() alone, as the command does it.
    $walk = new Modules\ZoneManagement\Console\CityRehearse();
    (new ReflectionMethod($walk, 'walk'))->invoke($walk, $baf->fresh());
    $lines = (new ReflectionProperty($walk, 'lines'))->getValue($walk);
    check('the rehearsal goes through', collect($lines)->where('needed', true)->where('ok', false)->isEmpty() && count($lines) >= 7, $lines);
    $said = $baf->fresh()->checklist;
    $said['test'] += ['at' => now()->addSecond()->toDateTimeString(), 'ok' => true, 'lines' => $lines];
    $said['test']['at'] = now()->addSecond()->toDateTimeString();
    $baf->fresh()->update(['checklist' => $said]);
    check('asked once', Modules\ZoneManagement\Console\CityRehearse::waiting()->isEmpty());

    [$code] = panel('POST', '/admin/cities/setup/' . $baf->id . '/status', ['to' => 'open'], $office);
    check('opening is for the super-admin alone', $code === 403, $code);
    app(Modules\ZoneManagement\Service\CityService::class)->wait(Cities::get($baf->id), $rb, true);
    panel('POST', '/admin/cities/setup/' . $baf->id . '/status', ['to' => 'open'], $boss);
    app()->terminate();
    $baf->refresh();
    check('Bafoussam is open', $baf->status === City::OPEN && $baf->opened_at !== null && Cities::find('Bafoussam')['status'] === 'open', $baf->only('status', 'opened_at'));
    check('who waited was told', DB::table('app_notifications')->where('user_id', $rb->id)->where('action', 'city_open')->exists());
    panel('POST', '/admin/cities/setup/' . $baf->id . '/status', ['to' => 'paused'], $boss);
    [, $b] = api('POST', '/api/customer/ride/get-estimated-fare', ['pickup_coordinates' => '[5.478,10.418]', 'destination_coordinates' => '[5.49,10.42]', 'pickup_address' => 'A', 'destination_address' => 'B', 'type' => 'ride_request', 'ride_request_type' => 'regular'], $rf);
    check('paused: no new booking', ($b['response_code'] ?? '') === 'city_not_open_403' && str_contains($b['message'], 'paused'), $b);
    $o->move($baf->fresh(), City::OPEN, 'Test');
    check('and started again without going through it all', $baf->fresh()->status === City::OPEN);

    /* ---------------------------------------------------------------- side by side */
    DB::table('demand_gaps')->insert(['kind' => 'no_driver', 'service' => 'ride', 'city_id' => $id('buea'), 'latitude' => 4.155, 'longitude' => 9.29, 'asked' => 3, 'created_at' => now()]);
    $rows = app(CityPulse::class)->rows()->keyBy('name');
    check('Buea: 2 asked, both served, one came back, one found nobody', $rows['Buea']['asked'] === 2 && $rows['Buea']['served'] === 100 && $rows['Buea']['back'] === 100 && $rows['Buea']['no_driver'] === 1, $rows['Buea']);
    [$code, $html] = panel('GET', '/admin/cities', [], $boss);
    check('the page of all cities', $code === 200 && str_contains($html, 'Bafoussam') && str_contains($html, 'Buea'), $code);
    [, $html] = panel('GET', '/admin/cities', [], $ngum);
    check('a manager\'s: only theirs', str_contains($html, 'Bamenda') && !str_contains($html, '>Buea<'));

    /* ---------------------------------------------------------------- papers */
    City::find($id('bamenda'))->update(['driver_papers' => [['key' => 'qr', 'name' => 'QR card']], 'settings' => ['visiting_drivers' => 'approval']]);
    foreach ([[$df, 'bamenda'], [$db, 'buea']] as [$who, $slug]) {
        DB::table('driver_city_permits')->insert(['driver_id' => $who->id, 'city_id' => $id($slug), 'status' => 'waiting', 'papers' => '{"qr":{"file":"driver-papers/none.jpg","number":"77"}}', 'created_at' => now(), 'updated_at' => now()]);
    }
    [$code, $html] = panel('GET', '/admin/cities/papers', [], $ngum);
    check('papers for Bamenda, not for Buea', $code === 200 && str_contains($html, 'Driverfako') && !str_contains($html, 'Driverbam'), $code);
    $permit = (int)DB::table('driver_city_permits')->where('city_id', $id('bamenda'))->value('id');
    $other = (int)DB::table('driver_city_permits')->where('city_id', $id('buea'))->value('id');
    check('not another city\'s', panel('POST', "/admin/cities/papers/$other", ['decision' => 'approved'], $ngum)[0] === 404);
    check('no work before', !Modules\UserManagement\Service\DriverPresence::mayWork((string)$df->id, (string)$bamenda->id));
    panel('POST', "/admin/cities/papers/$permit", ['decision' => 'approved'], $ngum);
    check('accepted: the driver may work in Bamenda', Modules\UserManagement\Service\DriverPresence::mayWork((string)$df->id, (string)$bamenda->id));

    /* ---------------------------------------------------------------- settings, and staff's cities */
    panel('POST', '/admin/cities/setup/' . $id('buea') . '/settings', ['search_km' => '6', 'support_phone' => '+237611', 'services' => array_values(array_diff(Modules\ZoneManagement\Lib\CitySettings::SERVICES, ['tours'])), 'paper_name' => ['Green card', '', ''], 'aliases' => 'Boya, Gbea', 'reach_km' => 9], $boss);
    $buea = Cities::find('Boya');
    check('a city\'s own settings', $buea && $buea['settings']['search_km'] === 6 && $buea['settings']['support_phone'] === '+237611' && $buea['services'] === ['tours' => false] && $buea['papers'][0]['name'] === 'Green card', $buea);
    [$code, $html] = panel('GET', '/admin/employee/edit/' . $ngum->id, [], $boss);
    check('the staff form offers cities', $code === 200 && str_contains($html, 'name="cities[]"'), $code);
});
