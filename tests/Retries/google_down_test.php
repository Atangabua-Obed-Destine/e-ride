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
    check('second poll served from the stored estimate', !isset($live2['error']) && $routeCalls === 1, $routeCalls);

    // Addresses
    $lm = Landmark::create(['name' => 'Test Roundabout Zx', 'area' => 'Nkwen', 'latitude' => 5.9640, 'longitude' => 10.1600, 'is_active' => 1, 'uses' => 0]);
    $addr = addressAt(5.9631, 10.1591);
    check('address = nearest landmark', $addr === 'Near Test Roundabout Zx, Nkwen, Cameroon', $addr);
    check('no point gives N/A, no error', addressAt(null, null) === 'N/A');
    $far = addressAt(4.05, 9.7);
    check('far from any landmark: zone name or coordinates', $far !== '' && !str_starts_with($far, 'Near Test'), $far);

    $controller = app(\Modules\BusinessManagement\Http\Controllers\Api\Customer\ConfigController::class);
    $req = Request::create('/api/customer/config/geocode-api', 'GET', ['lat' => 5.9631, 'lng' => 10.1591]);
    $req->headers->set('X-Localization', 'fr');
    $res = $controller->geocodeApi($req)->getData(true);
    check('customer geocode answers in Google\'s shape', ($res['data']['status'] ?? null) === 'OK' && ($res['data']['results'][0]['formatted_address'] ?? '') === 'Près de Test Roundabout Zx, Nkwen, Cameroon', $res['data'] ?? $res);

    $driver = app(\Modules\BusinessManagement\Http\Controllers\Api\Driver\ConfigController::class);
    $res = $driver->geocodeApi(Request::create('/api/driver/config/geocode-api', 'GET', ['lat' => 5.9631, 'lng' => 10.1591]))->getData(true);
    check('driver geocode too', str_starts_with($res['data']['results'][0]['formatted_address'] ?? '', 'Near Test Roundabout Zx'), $res['data'] ?? $res);

    // Google working: its own answer is used, not the estimate.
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
