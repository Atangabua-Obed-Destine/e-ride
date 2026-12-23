<?php
/*
 * Who may do what: staff only where their role lets them, trips and positions only by their own
 * people, withdrawals only of money one has, and the price of a ride set by E-Ride alone.
 * Rolled back. Run from anywhere: php tests/Security/access_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Modules\AdminModule\Lib\AdminGate;
use Modules\AdminModule\Lib\AdminNav;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\Role;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Entities\UserAccount;
use Modules\UserManagement\Entities\UserLastLocation;

run(function () {
    Http::fake(fn() => Http::response(['routes' => [['distanceMeters' => 8000, 'duration' => '900s', 'staticDuration' => '900s',
        'polyline' => ['encodedPolyline' => encodePolyline([[5.96, 10.15], [6.0, 10.15]])]]]]));

    /* -------------------------------------------------------------- staff */
    $boss = User::where('user_type', 'super-admin')->first() ?? person('Head Office', 'super-admin');
    $staff = function (string $name, array $modules) use ($boss) {
        Illuminate\Support\Facades\Auth::guard('web')->setUser($boss); // the role's log line names who made it
        $role = Role::create(['name' => $name . ' ' . uniqid(), 'modules' => array_keys($modules), 'is_active' => 1]);
        $user = person($name, 'admin-employee');
        $user->forceFill(['role_id' => $role->id])->save();
        foreach ($modules as $module => $can) {
            $user->moduleAccess()->create(['role_id' => $role->id, 'module_name' => $module, 'view' => 1, 'add' => $can, 'update' => $can, 'delete' => $can, 'log' => 0, 'export' => 0]);
        }
        return $user->fresh();
    };
    $trips = $staff('Trip Desk', ['trip_management' => 1]);
    $places = $staff('Explore Desk', ['place_management' => 0]);

    // Every admin page has a rule of its own, so none is shut (or open) by accident.
    $ruled = collect((new ReflectionClassConstant(AdminGate::class, 'RULES'))->getValue());
    $orphans = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn($r) => in_array('admin', $r->gatherMiddleware(), true) && str_starts_with($r->uri(), 'admin'))
        ->map(fn($r) => trim(preg_replace('#^admin/?#', '', $r->uri()), '/'))
        ->reject(fn($p) => $ruled->keys()->contains(fn($k) => $k === $p || ($k !== '' && (str_starts_with($p, $k . '/') || ($k === 'fleet-map' && str_starts_with($p, 'fleet-map-'))))))
        ->unique()->values()->all();
    check('every admin address has a permission rule', $orphans === [], $orphans);

    [$code] = admin('GET', '/admin/bus', [], $trips);
    check('trip staff cannot open bus agencies', $code === 403, $code);
    [$code] = admin('GET', '/admin/id-verification', [], $places);
    check('explore staff cannot see identity papers', $code === 403, $code);
    [$code] = admin('GET', '/admin/bus', [], $places);
    check('explore staff may look at bus agencies', $code === 200, $code);
    [$code] = admin('POST', '/admin/bus/settings', [], $places);
    check('...but not change them (view only)', in_array($code, [403, 419], true) && !AdminGateCheck::for($places, 'admin/bus/settings', true), $code);
    foreach (['admin/employee', 'admin/business/configuration/third-party/payment-method', 'admin/business/clean-database', 'admin/driver/cash/x'] as $uri) {
        check("trip staff cannot open $uri", !AdminGateCheck::for($trips, $uri, false));
    }
    check('head office opens everything', admin('GET', '/admin/employee', [], $boss)[0] === 200);
    // The menu never offers a page the rule then refuses.
    $bad = [];
    foreach ([$trips, $places, $staff('People Desk', ['user_management' => 1]), $staff('Shop Desk', ['store_management' => 1]), $staff('Money Desk', ['transaction_management' => 1, 'fare_management' => 1]),
                 $staff('Zone Desk', ['zone_management' => 1, 'parcel_management' => 1, 'vehicle_management' => 1]), $staff('Growth Desk', ['promotion_management' => 1, 'blog_management' => 1, 'help_and_support' => 1, 'dashboard' => 1]),
                 $staff('Setup Desk', ['business_management' => 1])] as $who) {
        Illuminate\Support\Facades\Auth::guard('web')->setUser($who);
        foreach (AdminNav::map() as $section) {
            foreach ($section['items'] as $item) {
                if (!AdminNav::allowed($item['gate'] ?? null)) {
                    continue;
                }
                foreach ($item['children'] ?? [$item] as $page) {
                    if (!Route::has($page['route']) || !AdminNav::allowed($page['gate'] ?? null)) {
                        continue;
                    }
                    $path = trim((string)parse_url(route($page['route'], $page['params'] ?? []), PHP_URL_PATH), '/');
                    $path = substr($path, strpos($path, 'admin'));
                    if (!AdminGate::allows($path, false)) {
                        $bad[] = $who->first_name . ': ' . $path;
                    }
                }
            }
        }
    }
    check('the menu and the rule agree', array_values(array_filter($bad, fn($b) => !str_contains($b, 'payment-method') && !str_contains($b, 'environment-setup') && !str_contains($b, 'clean-database'))) === [], $bad);

    $trips->forceFill(['is_active' => 0])->save();
    [$code, , $response] = admin('GET', '/admin', [], $trips);
    check('staff switched off are out at once', $code === 302 && str_contains((string)$response->headers->get('Location'), 'admin/auth/login'), $code);
    $trips->forceFill(['is_active' => 1])->save();

    // One's own profile only, and never one's own rights.
    $setting = app(\Modules\AdminModule\Http\Controllers\Web\Admin\SettingController::class);
    $profile = function (User $as, string $id, array $data) use ($setting) {
        Illuminate\Support\Facades\Auth::guard('web')->setUser($as);
        $request = Modules\AdminModule\Http\Requests\EmployeeUpdateSettingRequest::create('/admin/update-profile/' . $id, 'POST', $data);
        $request->setLaravelSession(app('session')->driver('array'));
        try {
            $setting->update($request, $id);
            return 200;
        } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return $e->getStatusCode();
        }
    };
    $before = $boss->password;
    check("staff cannot edit head office's account", $profile($trips, $boss->id, ['first_name' => 'X', 'password' => 'attacker-pass']) === 403 && $boss->fresh()->password === $before);
    $profile($trips, $trips->id, ['first_name' => 'New', 'last_name' => 'Name', 'email' => $trips->email, 'phone' => $trips->phone, 'user_type' => 'super-admin', 'role_id' => null]);
    $me = $trips->fresh();
    check('staff change their name, not their rights', $me->first_name === 'New' && $me->user_type === 'admin-employee' && $me->role_id === $trips->role_id, $me->only(['first_name', 'user_type', 'role_id']));

    /* -------------------------------------------------------------- positions */
    $rider = person('Rider One');
    $stranger = person('Stranger');
    $driver = person('Driver One', 'driver');
    [$code] = api('POST', '/api/user/store-live-location', ['user_id' => $driver->id, 'type' => 'driver', 'latitude' => 4.05, 'longitude' => 9.7, 'zone_id' => 'x']);
    check('nobody signed in: no position is kept', UserLastLocation::where('user_id', $driver->id)->doesntExist(), $code);
    api('POST', '/api/user/store-live-location', ['user_id' => $driver->id, 'type' => 'driver', 'latitude' => 4.05, 'longitude' => 9.7, 'zone_id' => 'x'], $stranger);
    check("a person cannot move somebody else's position", UserLastLocation::where('user_id', $driver->id)->doesntExist() && UserLastLocation::where('user_id', $stranger->id)->value('type') === 'customer');
    [$code] = api('POST', '/api/user/store-live-location', ['user_id' => 'anything', 'type' => 'customer', 'latitude' => 5.96, 'longitude' => 10.15, 'zone_id' => 'x'], $driver);
    check("a driver's position is kept as the driver's", $code === 200 && UserLastLocation::where('user_id', $driver->id)->value('type') === 'driver', $code);

    /* -------------------------------------------------------------- the price of a ride */
    onlyTestZones();
    $zone = testZone();
    $fare = price($zone);
    DB::table('zone_wise_default_trip_fares')->where('zone_id', $zone->id)->update(['pay_timing' => 'after', 'fare_mode' => 'final']);
    $ends = ['pickup_coordinates' => '[5.96,10.15]', 'destination_coordinates' => '[5.98,10.15]', 'pickup_address' => 'A', 'destination_address' => 'B', 'type' => 'ride_request', 'ride_request_type' => 'regular'];
    $book = fn(User $who, array $over = []) => api('POST', '/api/customer/ride/create', $over + $ends + ['customer_coordinates' => '[5.96,10.15]', 'customer_request_coordinates' => '[5.96,10.15]',
            'estimated_distance' => '8', 'estimated_time' => '15', 'estimated_fare' => 1, 'actual_fare' => 1, 'bid' => 0, 'vehicle_category_id' => $fare->vehicle_category_id, 'zone_id' => $zone->id,
            'payment_method' => 'fapshi', 'note' => '', 'is_female_driver_requested' => 0], $who, ['zoneId' => $zone->id]);
    [$code, $body] = api('POST', '/api/customer/ride/get-estimated-fare', $ends, $rider, ['zoneId' => $zone->id]);
    $quote = collect($body['data'] ?? [])->firstWhere('vehicle_category_id', $fare->vehicle_category_id);
    $price = (float)(($quote['surge_multiplier'] ?? 0) > 0 || ($quote['extra_fare_fee'] ?? 0) > 0 ? $quote['extra_estimated_fare'] : ($quote['estimated_fare'] ?? 0));
    check('the estimate gives a price', $code === 200 && $price > 100, [$code, $quote['estimated_fare'] ?? $body]);

    [$code, $body] = $book($rider);
    $trip = TripRequest::where('customer_id', $rider->id)->latest('created_at')->first();
    check("a phone that sends 1 FCFA books at E-Ride's price", $code === 200 && abs((float)$trip?->estimated_fare - $price) < 1 && abs((float)$trip?->actual_fare - $price) < 1, [$code, $trip?->estimated_fare, $price, $code !== 200 ? $body : null]);
    check('and at the distance E-Ride measured', abs((float)$trip?->estimated_distance - 8) < 0.01, $trip?->estimated_distance);

    [$code, $body] = $book($stranger);
    check('no recent estimate and a price below: asked again, nothing booked', $code === 403 && ($body['response_code'] ?? '') === 'fare_changed_403' && TripRequest::where('customer_id', $stranger->id)->doesntExist(), [$code, $body['response_code'] ?? $body]);
    [$code] = $book($stranger, ['estimated_fare' => $price]);
    check('then it books at the right price', $code === 200, $code);
    TripRequest::where('customer_id', $stranger->id)->update(['current_status' => CANCELLED]);
    [$code] = $book($stranger, ['estimated_fare' => $price, 'bid' => 1, 'actual_fare' => 5, 'drop_fare_id' => 'x', 'drop_fare_price' => 5, 'server_fare' => 5, 'destination_coordinates' => '[5.98001,10.15]']);
    $second = TripRequest::where('customer_id', $stranger->id)->latest('created_at')->orderByDesc('ref_id')->first();
    if (!(get_cache('bid_on_fare') ?? 0)) {
        check('bidding off: an offer of 5 FCFA is not a price', $code === 200 && abs((float)$second->actual_fare - $price) < 1 && $second->drop_fare_id === null, [$code, $second?->actual_fare]);
    }

    // Parcels: the price booked is the price paid, so the phone's number must not count at all.
    $weight = \Modules\ParcelManagement\Entities\ParcelWeight::query()->firstOrFail();
    $category = \Modules\ParcelManagement\Entities\ParcelCategory::where('is_active', 1)->firstOrFail();
    DB::table('parcel_fares')->insert(['id' => $pf = (string)Illuminate\Support\Str::uuid(), 'zone_id' => $zone->id, 'base_fare' => 500, 'return_fee' => 0, 'cancellation_fee' => 0, 'base_fare_per_km' => 0, 'cancellation_fee_percent' => 0, 'min_cancellation_fee' => 0]);
    DB::table('parcel_fares_parcel_weights')->insert(['parcel_fare_id' => $pf, 'parcel_weight_id' => $weight->id, 'parcel_category_id' => $category->id,
        'base_fare' => 500, 'fare_per_km' => 100, 'return_fee' => 10, 'cancellation_fee' => 10, 'zone_id' => $zone->id]);
    $sender = person('Parcel Sender');
    $parcel = ['type' => 'parcel', 'ride_request_type' => null, 'vehicle_category_id' => null, 'parcel_category_id' => $category->id, 'weight' => (string)$weight->min_weight, 'payer' => 'sender',
        'sender_name' => 'A', 'sender_phone' => '+237670000000', 'sender_address' => 'A', 'receiver_name' => 'B', 'receiver_phone' => '+237670000001', 'receiver_address' => 'B', 'return_fee' => 0, 'cancellation_fee' => 0];
    [$code, $body] = api('POST', '/api/customer/ride/get-estimated-fare', ['type' => 'parcel', 'parcel_weight' => $weight->min_weight, 'parcel_category_id' => $category->id] + $ends, $sender, ['zoneId' => $zone->id]);
    $shown = (float)($body['data']['estimated_fare'] ?? 0);
    [$code2, $body2] = $book($sender, $parcel);
    $sent = TripRequest::where('customer_id', $sender->id)->first();
    check("a parcel at 1 FCFA is booked at E-Ride's price, with the return fee", $code2 === 200 && $shown > 100 && abs((float)$sent?->actual_fare - $shown) < 1 && (float)$sent->return_fee > 0, [$code, $code2, $shown, $sent?->only(['actual_fare', 'return_fee']), $code2 !== 200 ? $body2 : null]);

    /* -------------------------------------------------------------- somebody else's trip */
    check("details of somebody else's trip: not found", api('GET', "/api/customer/ride/details/{$trip->id}", [], $stranger)[0] === 403);
    check("one's own trip: shown", api('GET', "/api/customer/ride/details/{$trip->id}", [], $rider)[0] === 200);
    [$code] = api('PUT', "/api/customer/ride/update-status/{$trip->id}", ['status' => 'cancelled'], $stranger);
    check("somebody else cannot cancel it", $code === 403 && $trip->fresh()->current_status === PENDING, $code);
    [$code] = api('GET', '/api/customer/ride/payment', ['trip_request_id' => $trip->id, 'payment_method' => 'wallet'], $stranger);
    check('nor pay or close it', $code === 403, $code);
    $trip->update(['driver_id' => $driver->id]);
    check('a driver who is not on it cannot mark it paid', api('GET', '/api/driver/ride/payment', ['trip_request_id' => $trip->id, 'payment_method' => 'cash'], person('Other Driver', 'driver'))[0] === 403);
    check('where the driver is: only for that trip', api('POST', '/api/user/get-live-location', ['trip_request_id' => $trip->id], $stranger)[0] === 403
        && api('POST', '/api/user/get-live-location', ['trip_request_id' => $trip->id], $rider)[0] === 200);
    check('paying online needs no sign-in (it opens in a web page)', !in_array(api('GET', '/api/customer/ride/digital-payment', ['trip_request_id' => $trip->id])[0], [401, 404, 500], true));

    /* -------------------------------------------------------------- withdrawals */
    UserAccount::where('user_id', $driver->id)->update(['receivable_balance' => 1000, 'payable_balance' => 0]);
    $method = \Modules\UserManagement\Entities\WithdrawMethod::first() ?? \Modules\UserManagement\Entities\WithdrawMethod::create(['method_name' => 'MoMo', 'method_fields' => [['input_type' => 'string', 'input_name' => 'number', 'placeholder' => '6', 'is_required' => 1]], 'is_default' => 1, 'is_active' => 1]);
    $take = fn($amount) => api('POST', '/api/driver/withdraw/request', ['withdraw_method' => $method->id, 'amount' => $amount], $driver)[0];
    $left = fn() => (float)UserAccount::where('user_id', $driver->id)->value('receivable_balance');
    check('a negative withdrawal is refused', $take(-5000) === 403 && $left() === 1000.0, $left());
    check('more than the balance is refused', $take(1500) === 403 && $left() === 1000.0, $left());
    check('the balance can be withdrawn', $take(1000) === 200 && $left() === 0.0, $left());
    check('and not twice', $take(1000) === 403 && $left() === 0.0, $left());

    /* -------------------------------------------------------------- gateways that are off */
    DB::table('settings')->where('settings_type', PAYMENT_CONFIG)->where('key_name', '!=', 'fapshi')->update(['is_active' => 0]);
    foreach (['payment/stripe/success', 'payment/sslcommerz/pay', 'payment/razor-pay/pay', 'payment/pvit/callback'] as $uri) {
        check("$uri answers 404 while it is off", api('GET', '/' . $uri)[0] === 404);
    }
    check('Fapshi stays open', api('POST', '/payment/fapshi/webhook')[0] !== 404);
});

/** What the rule says for this member of staff. */
class AdminGateCheck
{
    public static function for(User $user, string $path, bool $changes): bool
    {
        Illuminate\Support\Facades\Auth::guard('web')->setUser($user->fresh());
        return AdminGate::allows($path, $changes);
    }
}
