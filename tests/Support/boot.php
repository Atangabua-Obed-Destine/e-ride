<?php
/*
 * Shared start for the plain PHP tests: boots E-Ride on the local database with an array cache,
 * opens one transaction that is always rolled back, and fakes every outside call.
 *   require __DIR__ . '/../Support/boot.php';   (set $live = true before it for live mode)
 *   run(function () { ... check('what', $ok, $detail); ... });
 */
foreach (['CACHE_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync'] + (!empty($live) ? ['APP_MODE' => 'live'] : []) as $k => $v) {
    putenv("$k=$v");
    $_ENV[$k] = $_SERVER[$k] = $v;
}
define('KEEP_LANGUAGE_FILES', true); // translate() writes new texts into the language file; a test must not
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'session.driver' => 'array', 'broadcasting.default' => 'null', 'app.debug' => false]);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Entities\UserAccount;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . mb_substr(json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 600) . ']' : '') . "\n";
}

/** A person for the test, with an account and a level like real ones. */
function person(string $name, string $type = 'customer', array $more = []): User
{
    $email = Str::slug($name) . '.' . Str::lower(Str::random(8)) . '@test.invalid';
    User::forceCreate($more + ['first_name' => $name, 'last_name' => 'Test', 'email' => $email, 'phone' => '+2376' . random_int(10000000, 99999999),
            'password' => bcrypt('first-password'), 'user_type' => $type, 'is_active' => 1]);
    $user = User::where('email', $email)->firstOrFail();
    UserAccount::firstOrCreate(['user_id' => $user->id]);
    if ($level = \Modules\UserManagement\Entities\UserLevel::where('user_type', $type)->orderBy('sequence')->first()) {
        $user->forceFill(['user_level_id' => $level->id])->save();
    }
    return $user->fresh();
}

/** One request through the whole application, as this person (null: nobody). [status, decoded body, response]. */
function api(string $method, string $uri, array $data = [], ?User $as = null, array $headers = []): array
{
    foreach (array_keys(config('auth.guards')) as $guard) {
        Auth::guard($guard)->forgetUser();
    }
    app('auth')->forgetGuards();
    app()->setLocale('en'); // a new request, not the last one's language
    $server = ['HTTP_ACCEPT' => 'application/json'];
    foreach ($headers as $k => $v) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
    }
    if ($as) {
        Passport::actingAs($as, [], 'api');
    }
    $request = Request::create($uri, $method, $data, [], [], $server);
    $response = app(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    return [$response->getStatusCode(), json_decode((string)$response->getContent(), true), $response];
}

/** One request to the admin panel or a portal as this member of staff ($json: as a script on the page asks). */
function admin(string $method, string $uri, array $data = [], ?User $as = null, bool $json = false): array
{
    app('auth')->forgetGuards();
    app('auth')->shouldUse('web'); // a phone's request before it left 'api' as the one in use
    if ($as) {
        Auth::guard('web')->setUser($as->fresh());
    }
    $request = Request::create($uri, $method, $data);
    $json && $request->headers->set('Accept', 'application/json');
    $response = app(Illuminate\Contracts\Http\Kernel::class)->handle($request);
    return [$response->getStatusCode(), (string)$response->getContent(), $response];
}

/** A service zone: a square of $halfKm around a point (default: Bamenda), alone on the map, with fares for a test car. */
function testZone(string $name = 'Test Bamenda', float $lat = 5.96, float $lng = 10.155, float $halfKm = 12, bool $active = true): Modules\ZoneManagement\Entities\Zone
{
    $d = $halfKm / 111;
    $points = [[$lat - $d, $lng - $d], [$lat - $d, $lng + $d], [$lat + $d, $lng + $d], [$lat + $d, $lng - $d], [$lat - $d, $lng - $d]];
    $name .= ' ' . Str::lower(Str::random(5));
    Modules\ZoneManagement\Entities\Zone::create(['name' => $name, 'is_active' => $active, 'coordinates' => new MatanYadaev\EloquentSpatial\Objects\Polygon([
        new MatanYadaev\EloquentSpatial\Objects\LineString(array_map(fn($p) => new MatanYadaev\EloquentSpatial\Objects\Point($p[0], $p[1]), $points))])]);
    return Modules\ZoneManagement\Entities\Zone::where('name', $name)->firstOrFail();
}

/** The local database's own zones are put aside for the test (rolled back with it). */
function onlyTestZones(): void
{
    DB::table('zones')->update(['is_active' => 0, 'deleted_at' => now()]);
}

/** A price for one vehicle category in a zone: base + per km, everything else 0. */
function price(Modules\ZoneManagement\Entities\Zone $zone, float $base = 200, float $perKm = 100, ?string $categoryId = null): Modules\FareManagement\Entities\TripFare
{
    $categoryId ??= testCategory()->id;
    $none = ['waiting_fee_per_min' => 0, 'cancellation_fee_percent' => 0, 'min_cancellation_fee' => 0, 'idle_fee_per_min' => 0, 'trip_delay_fee_per_min' => 0, 'penalty_fee_for_cancel' => 0, 'fee_add_to_next' => 0];
    $default = Modules\FareManagement\Entities\ZoneWiseDefaultTripFare::firstOrCreate(['zone_id' => $zone->id], ['base_fare' => $base, 'base_fare_per_km' => $perKm, 'category_wise_different_fare' => 0] + $none);
    return Modules\FareManagement\Entities\TripFare::create(['zone_id' => $zone->id, 'zone_wise_default_trip_fare_id' => $default->id, 'vehicle_category_id' => $categoryId, 'base_fare' => $base, 'base_fare_per_km' => $perKm] + $none);
}

function testCategory(string $type = 'car'): Modules\VehicleManagement\Entities\VehicleCategory
{
    static $made = [];
    if (!isset($made[$type])) {
        $name = 'Test ' . $type . ' ' . Str::random(5);
        Modules\VehicleManagement\Entities\VehicleCategory::create(['name' => $name, 'description' => 'test', 'image' => 'x.png', 'type' => $type, 'is_active' => 1]);
        $made[$type] = Modules\VehicleManagement\Entities\VehicleCategory::where('name', $name)->firstOrFail(); // read back: the model made has no usable id
    }
    return $made[$type];
}

/** An approved driver with a car, online, last heard of $minutesAgo minutes ago at this point. */
function driverAt(string $name, float $lat, float $lng, int $minutesAgo = 0, ?string $categoryId = null, array $details = []): User
{
    $driver = person($name, 'driver', ['fcm_token' => 'test-' . Str::random(10)]);
    DB::table('driver_details')->updateOrInsert(['user_id' => $driver->id], $details + ['is_online' => 1, 'availability_status' => 'available', 'ride_count' => 0, 'parcel_count' => 0, 'same_time_for_every_day' => 1,
            'home_city_id' => Modules\ZoneManagement\Lib\Cities::at($lat, $lng)['id'] ?? null, 'is_paused' => 0]);
    DB::table('driver_availability_schedules')->insert(['id' => (string)Str::uuid(), 'user_id' => $driver->id, 'day_of_week' => 0, 'start_time' => '00:00:00', 'end_time' => '23:59:59']);
    $model = DB::table('vehicle_models')->first();
    DB::table('vehicles')->insert(['id' => (string)Str::uuid(), 'ref_id' => random_int(900000, 999999), 'brand_id' => $model->brand_id ?? (string)Str::uuid(), 'model_id' => $model->id ?? (string)Str::uuid(), 'category_id' => $categoryId ?? testCategory()->id,
        'licence_plate_number' => 'TS ' . random_int(100, 999) . ' XX', 'licence_expire_date' => '2030-01-01', 'vin_number' => '', 'transmission' => '', 'fuel_type' => 'petrol', 'ownership' => 'driver', 'driver_id' => $driver->id, 'documents' => '[]', 'is_active' => 1]);
    DB::table('user_last_locations')->insert(['user_id' => $driver->id, 'type' => 'driver', 'latitude' => $lat, 'longitude' => $lng, 'zone_id' => Modules\ZoneManagement\Lib\Cities::zoneAt($lat, $lng)['id'] ?? null,
        'city_id' => Modules\ZoneManagement\Lib\Cities::at($lat, $lng)['id'] ?? null, 'created_at' => now(), 'updated_at' => now()->subMinutes($minutesAgo)]);
    return $driver->fresh();
}

function run(callable $tests): never
{
    global $pass, $fail;
    DB::beginTransaction();
    try {
        $tests();
    } catch (Throwable $e) {
        $fail++;
        echo 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . "\n  " . $e->getFile() . ':' . $e->getLine() . "\n" . collect($e->getTrace())->take(8)->map(fn($t) => '    ' . ($t['file'] ?? '') . ':' . ($t['line'] ?? ''))->implode("\n") . "\n";
    } finally {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }
    echo "\n$pass passed, $fail failed\n";
    exit($fail ? 1 : 0);
}
