<?php
/*
 * When Google refuses (billing off, quota, outage), routes and addresses still
 * come back: an estimated route, and the nearest landmark as the address.
 * Google is faked here; nothing leaves the machine. One transaction, rolled back.
 * Run from anywhere: php tests/Retries/google_down_test.php
 */
putenv('CACHE_DRIVER=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'broadcasting.default' => 'null']);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\PlaceManagement\Entities\Landmark;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail) . ']' : '') . "\n";
}

$googleDown = function () {
    Http::fake([
        'routes.googleapis.com/*' => Http::response(['error' => ['status' => 'PERMISSION_DENIED']], 403),
        'maps.googleapis.com/*' => Http::response(['status' => 'REQUEST_DENIED', 'results' => [], 'error_message' => 'You must enable Billing'], 200),
    ]);
};

DB::beginTransaction();
try {
    $googleDown();
    $a = [5.9631, 10.1591];
    $b = [5.9804, 10.1282];
    $straight = distanceCalculator(['from_latitude' => $a[0], 'from_longitude' => $a[1], 'to_latitude' => $b[0], 'to_longitude' => $b[1]]);

    // Routes
    $r = getRoutes($a, $b);
    check('routes come back when Google refuses', !isset($r['error']) && count($r) === 2, $r['error'] ?? null);
    $drive = collect($r)->firstWhere('drive_mode', 'DRIVE');
    $bike = collect($r)->firstWhere('drive_mode', 'TWO_WHEELER');
    check('marked as estimated', ($drive['estimated'] ?? false) === true && ($bike['estimated'] ?? false) === true);
    check('distance = straight line x 1.36', abs($drive['distance'] - round($straight * 1.36, 2)) < 0.02, [$drive['distance'], $straight * 1.36]);
    check('time at about 21 km/h', abs($drive['duration_sec'] - $straight * 1.36 / 21 * 3600) < 5, $drive['duration_sec']);
    check('motorbike a little faster, same distance', $bike['duration_sec'] < $drive['duration_sec'] && $bike['distance'] == $drive['distance']);
    check('a polyline the apps can draw', polylineLengthKm($drive['encoded_polyline']) > 0);

    $mid = [5.975, 10.17];
    $r2 = getRoutes($a, $b, [$mid]);
    check('a stop on the way makes it longer', $r2[1]['distance'] > $drive['distance'], [$r2[1]['distance'], $drive['distance']]);
    check('missing point still reports an error', isset(getRoutes([null, null], $b)['error']));

    // Live trip routes: the estimate is kept for a moment, not asked every poll.
    Http::swap(new \Illuminate\Http\Client\Factory());
    $googleDown();
    $live1 = liveTripRoutes('test-trip-google-down', 'trip', $a, $b);
    $live2 = liveTripRoutes('test-trip-google-down', 'trip', $a, $b);
    $routeCalls = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), 'routes.googleapis.com'))->count();
    check('live trip gets an estimate', !isset($live1['error']) && !empty($live1[0]['estimated']));
    check('second poll served from the stored estimate', !isset($live2['error']) && $routeCalls <= 1, $routeCalls);

    // Addresses
    $lm = Landmark::create(['name' => 'Test Roundabout Zx', 'area' => 'Nkwen', 'latitude' => 5.9640, 'longitude' => 10.1600, 'is_active' => 1, 'uses' => 0]);
    $addr = addressAt(5.9640, 10.1600);
    check('address = nearest landmark', $addr === 'Near Test Roundabout Zx, Nkwen, Cameroon', $addr);
    check('no point gives N/A, no error', addressAt(null, null) === 'N/A');
    $far = addressAt(4.05, 9.7);
    check('far from any landmark: zone name or coordinates', $far !== '' && !str_starts_with($far, 'Near Test'), $far);

    $controller = app(\Modules\BusinessManagement\Http\Controllers\Api\Customer\ConfigController::class);
    $req = Request::create('/api/customer/config/geocode-api', 'GET', ['lat' => 5.9640, 'lng' => 10.1600]);
    $req->headers->set('X-Localization', 'fr');
    $res = $controller->geocodeApi($req)->getData(true);
    check('customer geocode answers in Google\'s shape', ($res['data']['status'] ?? null) === 'OK' && ($res['data']['results'][0]['formatted_address'] ?? '') === 'Près de Test Roundabout Zx, Nkwen, Cameroon', $res['data'] ?? $res);

    $driver = app(\Modules\BusinessManagement\Http\Controllers\Api\Driver\ConfigController::class);
    $res = $driver->geocodeApi(Request::create('/api/driver/config/geocode-api', 'GET', ['lat' => 5.9640, 'lng' => 10.1600]))->getData(true);
    check('driver geocode too', str_starts_with($res['data']['results'][0]['formatted_address'] ?? '', 'Near Test Roundabout Zx'), $res['data'] ?? $res);

    // Google gone (no answer at all, not even a refusal), as when the server's own line is cut.
    \Illuminate\Support\Facades\Cache::flush();
    Http::swap(new \Illuminate\Http\Client\Factory());
    $asked = 0;
    Http::fake(function () use (&$asked) {
        $asked++;
        throw new \Illuminate\Http\Client\ConnectionException('Could not resolve host');
    });
    $gone = getRoutes($a, $b);
    check('Google unreachable: an estimated route, no error', !isset($gone['error']) && $gone[1]['estimated'] === true, $gone);
    check('Google unreachable: the nearest landmark', addressAt(5.9640, 10.1600) === 'Near Test Roundabout Zx, Nkwen, Cameroon');
    $search = $controller->placeApiAutocomplete(Request::create('/', 'GET', ['search_text' => 'Test Roundabout Zx', 'lat' => 5.96, 'lng' => 10.16]));
    check("Google unreachable: E-Ride's landmarks are still found", str_starts_with($search->getData(true)['data']['suggestions'][0]['placePrediction']['placeId'] ?? '', 'landmark:'), $search->getData(true));
    $details = $controller->placeApiDetails(Request::create('/', 'GET', ['placeid' => 'ChIJgone']));
    check('Google unreachable: a Google place says so, no error page', $details->getStatusCode() === 404 && $details->getData(true)['response_code'] === 'place_not_found_404');
    $table = $controller->distanceApi(Request::create('/', 'GET', ['origin_lat' => $a[0], 'origin_lng' => $a[1], 'destination_lat' => $b[0], 'destination_lng' => $b[1], 'mode' => 'driving']))->getData(true);
    check('Google unreachable: distances are estimated', ($table['data']['rows'][0]['elements'][0]['distance']['value'] ?? 0) > 1000, $table);
    getRoutes($a, $b);
    getRoutes($a, $b);
    $before = $asked;
    getRoutes($a, $b);
    check('after three failures Google is left alone for a minute (nobody waits for it again)', $asked === $before, [$before, $asked]);

    // Google working: its own answer is used, not the estimate.
    \Illuminate\Support\Facades\Cache::flush();
    Http::swap(new \Illuminate\Http\Client\Factory());
    Http::fake([
        'routes.googleapis.com/*' => Http::response(['routes' => [['distanceMeters' => 5000, 'duration' => '900s', 'staticDuration' => '900s', 'polyline' => ['encodedPolyline' => encodePolyline([$a, $b])]]]], 200),
        'maps.googleapis.com/*' => Http::response(['status' => 'OK', 'results' => [['formatted_address' => 'Commercial Avenue, Bamenda']]], 200),
    ]);
    $ok = getRoutes($a, $b);
    check('Google up: its route is used', $ok[1]['distance'] == 5.0 && $ok[1]['estimated'] === false, $ok[1] ?? $ok);
    check('Google up: its address is used', addressAt(5.9631, 10.1591) === 'Commercial Avenue, Bamenda');
} catch (Throwable $e) {
    $fail++;
    echo 'FAIL exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n{$pass} passed, {$fail} failed\n";
