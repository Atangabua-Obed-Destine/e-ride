<?php
/*
 * Closing an account: from the app, the website and the admin panel; erased after some days or only
 * hidden, as set. What stops it, what makes it wait, opening it again, and that every page of the other
 * person and of staff still opens afterwards. Rolled back.
 *   php tests/Accounts/closing_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\AccountClosure;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Service\AccountClosing;

run(function () {
    foreach (['papers', 'public', 'local'] as $disk) {
        Storage::fake($disk);
    }
    Http::fake(fn() => Http::response(['routes' => [['distanceMeters' => 3000, 'duration' => '400s', 'staticDuration' => '400s', 'polyline' => ['encodedPolyline' => 'x']]], 'access_token' => 't', 'expires_in' => 3600], 200));
    app()->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, fn() => new class { public function handle($r, $n, ...$x) { return $n($r); } });
    onlyTestZones();
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    $fare = price($zone, 300, 200);
    $set = function (string $mode, int $days) {
        AccountClosing::saveSettings($mode, $days);
        \App\Lib\BusinessSettingCache::flush();
    };
    $boss = User::where('user_type', 'super-admin')->first() ?? person('Head Office', 'super-admin');
    $closing = fn() => app(AccountClosing::class);
    $signIn = fn(User $u, string $side = 'customer') => api('POST', "/api/$side/auth/login", ['phone_or_email' => $u->phone, 'password' => 'first-password']);

    // 1. The settings.
    $set('erase', 14);
    [$code, $html] = admin('GET', '/admin/closed-accounts/settings', [], $boss);
    check('the settings page opens, with both ways', $code === 200 && str_contains($html, 'value="erase"') && str_contains($html, 'value="hide"'), $code);
    admin('PUT', '/admin/closed-accounts/settings', ['mode' => 'hide', 'days' => 5], $boss);
    \App\Lib\BusinessSettingCache::flush();
    check('hide can be chosen', AccountClosing::settings() === ['mode' => 'hide', 'days' => 5], AccountClosing::settings());
    admin('PUT', '/admin/closed-accounts/settings', ['mode' => 'erase', 'days' => 45], $boss);
    \App\Lib\BusinessSettingCache::flush();
    check('more than 30 days is refused: the policy promises it', AccountClosing::settings()['mode'] === 'hide');
    DB::table('business_settings')->where('settings_type', 'account_closing')->delete();
    \App\Lib\BusinessSettingCache::flush();
    check('no setting at all: nothing is erased by surprise', AccountClosing::settings()['mode'] === 'hide');
    $role = \Modules\UserManagement\Entities\Role::first();
    $staff = person('Clerk', 'admin-employee', ['role_id' => $role?->id]);
    check('staff without the right cannot change it', admin('PUT', '/admin/closed-accounts/settings', ['mode' => 'erase', 'days' => 0], $staff)[0] === 403);

    // 2. A ride between two people, a shop, a chat.
    $set('erase', 14);
    $rider = person('Ngwe', 'customer', ['fcm_token' => 'tok']);
    $driver = driverAt('Fon', 5.961, 10.151);
    $ends = ['pickup_coordinates' => '[5.96,10.15]', 'destination_coordinates' => '[5.98,10.17]', 'pickup_address' => 'Commercial Avenue', 'destination_address' => 'Nkwen', 'type' => 'ride_request', 'ride_request_type' => 'regular'];
    [$c, $b] = api('POST', '/api/customer/ride/create', $ends + ['customer_coordinates' => '[5.96,10.15]', 'customer_request_coordinates' => '[5.96,10.15]', 'estimated_distance' => '3', 'estimated_time' => '7', 'estimated_fare' => 990, 'actual_fare' => 990,
        'payment_method' => 'cash', 'bid' => 0, 'zone_id' => $zone->id, 'vehicle_category_id' => $fare->vehicle_category_id, 'note' => 'blue gate'], $rider);
    $trip = TripRequest::find($b['data']['id'] ?? null);
    check('a ride is asked', $c === 200 && $trip, $b);
    [$code, $b] = api('GET', '/api/user/closing', [], $rider->fresh());
    check('the app can say what closing does, and what stops it', $code === 200 && $b['data']['mode'] === 'erase' && $b['data']['days'] === 14 && $b['data']['erase_on'] === now()->addDays(14)->toDateString() && count($b['data']['stops']) === 1, $b);
    [$code, $b] = api('POST', '/api/user/delete', [], $rider->fresh());
    check('a trip under way: not closed, and told why', $code === 403 && str_contains($b['errors'][0]['message'] ?? '', 'trip is not finished') && !$rider->fresh()->trashed(), $b);
    api('POST', '/api/driver/ride/trip-action', ['trip_request_id' => $trip->id, 'action' => 'accepted'], $driver->fresh());
    DB::table('trip_requests')->where('id', $trip->id)->update(['current_status' => OUT_FOR_PICKUP, 'driver_id' => $driver->id]);
    [$code] = api('POST', '/api/user/delete', [], $driver->fresh());
    check('a driver on the way to a pickup: not closed', $code === 403 && !$driver->fresh()->trashed());
    DB::table('trip_requests')->where('id', $trip->id)->update(['current_status' => COMPLETED, 'payment_status' => PAID, 'paid_fare' => 990]);
    DB::table('trip_status')->where('trip_request_id', $trip->id)->update(['completed' => now()]);
    DB::table('driver_details')->where('user_id', $driver->id)->update(['availability_status' => 'available', 'ride_count' => 0]);
    DB::table('user_accounts')->whereIn('user_id', [$driver->id, $rider->id])->update(['payable_balance' => 0, 'receivable_balance' => 0, 'pending_balance' => 0, 'wallet_balance' => 0]);
    $channel = (string)Str::uuid();
    DB::table('channel_lists')->insert(['id' => $channel, 'channelable_id' => $trip->id, 'channelable_type' => TripRequest::class, 'created_at' => now(), 'updated_at' => now()]);
    foreach ([$rider, $driver] as $u) {
        DB::table('channel_users')->insert(['channel_id' => $channel, 'user_id' => $u->id, 'is_read' => 0, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('channel_conversations')->insert(['channel_id' => $channel, 'user_id' => $u->id, 'message' => 'Hello from ' . $u->first_name, 'created_at' => now(), 'updated_at' => now()]);
    }
    $shop = (string)Str::uuid();
    DB::table('market_shops')->insert(['id' => $shop, 'user_id' => $rider->id, 'kind' => 'shop', 'name' => 'Ngwe Shoes', 'slug' => 'ngwe-shoes-' . Str::lower(Str::random(6)), 'status' => 'live', 'created_at' => now(), 'updated_at' => now()]);
    $home = (string)Str::uuid();
    DB::table('listings')->insert(['id' => $home, 'owner_id' => $rider->id, 'type' => 'room', 'title' => 'Room at Ngwe', 'neighbourhood' => 'Nkwen', 'latitude' => 5.96, 'longitude' => 10.15, 'rent' => 10000, 'rent_period' => 'month', 'owner_role' => 'owner', 'status' => 'live', 'created_at' => now(), 'updated_at' => now()]);

    // Every page the driver and staff open, before and after.
    $skip = ['digital-payment', 'pay-digitally', 'deposit-pay', 'add-fund', 'logout', 'calculate-distance', 'export', 'papers'];
    $apiPages = fn(string $side) => collect(Route::getRoutes())->filter(fn($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), "api/$side/") && !Str::contains($r->uri(), $skip))->map(fn($r) => $r->uri())->unique()->values();
    $open = function (string $side, User $me) use ($apiPages, $trip, $channel) {
        $broken = [];
        foreach ($apiPages($side) as $uri) {
            [$code] = api('GET', '/' . preg_replace('/\{[^}]+\}/', $trip->id, $uri), ['limit' => 20, 'offset' => 1, 'trip_request_id' => $trip->id, 'ride_request_id' => $trip->id, 'channel_id' => $channel, 'status' => 'all', 'filter' => 'all_time', 'lat' => 5.96, 'lng' => 10.15, 'latitude' => 5.96, 'longitude' => 10.15, 'type' => 'ride_request'], $me->fresh());
            $code >= 500 && $broken[] = $uri;
        }
        return $broken;
    };
    // Every page of the panel that needs no id (some hundred), and the ones of this trip and its people.
    $adminPages = collect(Route::getRoutes())->filter(fn($r) => in_array('GET', $r->methods(), true) && str_starts_with($r->uri(), 'admin/') && !str_contains($r->uri(), '{')
        && !Str::contains($r->uri(), ['logout', 'backup', 'clean', 'software', 'addon', 'cache', 'test', 'auth/', 'status', 'store', 'download', 'send']))->map(fn($r) => '/' . $r->uri())->unique()->values()->all();
    $adminPages = [...$adminPages, "/admin/customer/show/{$rider->id}", "/admin/driver/show/{$driver->id}", "/admin/driver-conversation/$channel", "/admin/trip/details/{$trip->id}", "/admin/trip/details/{$trip->id}?page=log", "/admin/trip/list/all", '/admin/trip/list/completed', "/admin/trip/invoice/{$trip->id}", '/admin/customer', '/admin/driver', '/admin/transaction', '/admin/market/shops', '/admin/homes', '/admin/chatting', '/admin/driver-report', '/admin',
        '/admin/closed-accounts', '/admin/closed-accounts?tab=hidden', '/admin/closed-accounts?tab=erased', '/admin/closed-accounts?type=customer&search=a'];
    $openAdmin = fn() => array_values(array_filter($adminPages, function ($p) use ($boss) { ob_start(); try { return admin('GET', $p, ['file' => 'csv'], $boss)[0] >= 500; } finally { ob_end_clean(); } }));
    $driverBefore = $open('driver', $driver);
    $riderBefore = $open('customer', $rider);
    $adminBefore = $openAdmin(); getenv("SHOW") && print(implode("\n", $adminBefore) . "\n");
    check('the pages open to begin with', count($adminPages) > 100 && count($adminBefore) < 60 && count($driverBefore) < 5 && count($riderBefore) < 5, [count($adminPages), count($adminBefore), $apiPages('driver')->count(), $driverBefore, $apiPages('customer')->count(), $riderBefore]);

    // 3. Closed in the app.
    DB::table('oauth_access_tokens')->insert(['id' => 'tok-' . $rider->id, 'user_id' => $rider->id, 'client_id' => (string)Str::uuid(), 'revoked' => 0, 'expires_at' => now()->addYear()]);
    [$code, $b] = api('POST', '/api/user/delete', [], $rider->fresh());
    $closure = AccountClosure::where('user_id', $rider->id)->latest('id')->first();
    check('closed in the app', $code === 200 && User::find($rider->id) === null && $closure?->status === 'waiting' && $closure->source === 'app' && $closure->erase_on->isSameDay(now()->addDays(14)), [$b, $closure]);
    check('signed out on every phone, and no more pushes', !DB::table('oauth_access_tokens')->where('user_id', $rider->id)->where('revoked', 0)->exists() && User::withTrashed()->find($rider->id)->fcm_token === null);
    check('the shop and the room left the public pages', DB::table('market_shops')->where('id', $shop)->value('status') === 'closed' && DB::table('listings')->where('id', $home)->value('status') === 'paused');
    [$code, $b] = $signIn($rider);
    check('signing in says that it was closed, and until when it can be kept', $code === 403 && $b['response_code'] === 'account_closed_403' && str_contains($b['message'], now()->addDays(14)->format('d/m/Y')), $b);
    [, $b] = api('POST', '/api/customer/auth/login', ['phone_or_email' => $rider->phone, 'password' => 'not-the-password']);
    check('with a wrong password it says nothing of the kind', $b['response_code'] === 'auth_login_404', $b);
    [$code, $b] = api('POST', '/api/customer/auth/registration', ['first_name' => 'New', 'last_name' => 'One', 'phone' => $rider->phone, 'password' => 'another-password']);
    check('signing up with the number says so too', $code === 403 && $b['response_code'] === 'account_closed_403', $b);
    check('on a shop website too', \App\Lib\WebAccount::create('New One', $rider->phone, 'another-password', 'en') === 'account_closed');
    [$code, $html] = admin('GET', '/admin/closed-accounts', [], $boss);
    check('staff see it, with its day', $code === 200 && str_contains($html, $rider->phone) && str_contains($html, now()->addDays(14)->format('d M Y')), $code);

    // 4. They changed their mind.
    admin('PUT', "/admin/closed-accounts/{$rider->id}/keep", [], $boss);
    check('opened again, with the shop and the room', User::find($rider->id) && DB::table('market_shops')->where('id', $shop)->value('status') === 'live' && DB::table('listings')->where('id', $home)->value('status') === 'live' && $closure->fresh()->status === 'kept');
    [$code] = $signIn($rider);
    check('and signs in as before', $code === 200, $code);

    // 5. Its day comes, but money is still to be sent.
    $closing()->close($rider->fresh(), 'web');
    AccountClosure::where('user_id', $rider->id)->where('status', 'waiting')->update(['erase_on' => now()->subMinute()]);
    DB::table('money_backs')->insert(['id' => (string)Str::uuid(), 'trip_request_id' => $trip->id, 'customer_id' => $rider->id, 'amount' => 350, 'phone' => $rider->phone, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
    check('it waits', $closing()->tick() === 0 && AccountClosure::where('user_id', $rider->id)->latest('id')->first()->waits_for === 'money_back');
    [, $html] = admin('GET', '/admin/closed-accounts', [], $boss);
    check('and staff read why', str_contains($html, 'A deposit is to be sent back'));
    $todo = function () {
        \Illuminate\Support\Facades\Cache::flush();
        foreach ((new ReflectionClass(\Modules\AdminModule\Lib\BusinessPulse::class))->getProperties(ReflectionProperty::IS_STATIC) as $p) {
            $p->getName() === 'memo' && $p->setValue(null, []);
        }
        return \Modules\AdminModule\Lib\BusinessPulse::attentionCount('closed_waiting');
    };
    check('it is on the to-do list', $todo() === 1, $todo());
    DB::table('money_backs')->where('customer_id', $rider->id)->update(['status' => 'sent']);
    check('sent: erased', $closing()->tick() === 1);
    $gone = DB::table('users')->where('id', $rider->id)->first();
    $closure = AccountClosure::where('user_id', $rider->id)->latest('id')->first();
    check('nothing says who it was', $gone->phone === null && $gone->first_name === 'Deleted' && $closure->status === 'erased' && $closure->erased_at && ($closure->counts['trip_requests'] ?? 0) === 1, [$gone, $closure]);
    check('the number is free', \App\Lib\WebAccount::create('New One', $rider->phone, 'another-password', 'en') instanceof User);
    [, $b] = admin('GET', '/admin/closed-accounts?tab=erased', [], $boss);
    check('the erased list shows no name', !str_contains($b, 'Ngwe'));
    check('it cannot be opened again', $closing()->keep(User::withTrashed()->find($rider->id)) === false && User::find($rider->id) === null);

    // 6. Nobody else's page breaks.
    $broken = array_diff($open('driver', $driver), $driverBefore);
    check('every page of the driver still opens', $broken === [], $broken);
    $broken = array_diff($openAdmin(), $adminBefore);
    check('every page of staff still opens', $broken === [], $broken);
    [, $b] = api('GET', '/api/driver/ride/details/' . $trip->id, [], $driver->fresh());
    check('the driver reads a deleted account, and no address', ($b['data']['customer']['first_name'] ?? null) === 'Deleted' && !str_contains(json_encode($b), 'Commercial Avenue') && !str_contains(json_encode($b), 'blue gate'), $b['data']['customer'] ?? $b);
    [, $html] = admin('GET', "/admin/trip/details/{$trip->id}", [], $boss);
    check('staff too', str_contains($html, 'Deleted account') || str_contains($html, 'Deleted'), 0);

    // 7. The driver, by staff, hidden only.
    $set('hide', 14);
    $rider2 = person('Awa');
    DB::table('trip_requests')->where('id', $trip->id)->update(['customer_id' => $rider2->id]);
    $riderBefore = $open('customer', $rider2);
    admin('DELETE', "/admin/driver/delete/{$driver->id}", [], $boss);
    $closure = AccountClosure::where('user_id', $driver->id)->latest('id')->first();
    check('hidden, not erased', $closure?->status === 'hidden' && $closure->source === 'admin' && $closure->asked_by === $boss->id && $closure->erase_on === null && User::withTrashed()->find($driver->id)->phone === $driver->phone, $closure);
    check('and offline', (int)DB::table('driver_details')->where('user_id', $driver->id)->value('is_online') === 0);
    [, $b] = $signIn($driver, 'driver');
    check('signing in: closed, write to support', $b['response_code'] === 'account_closed_403' && !str_contains($b['message'], 'erased'), $b);
    AccountClosure::where('user_id', $driver->id)->update(['created_at' => now()->subYear()]);
    check('time does not erase a hidden account', $closing()->tick() === 0 && User::withTrashed()->find($driver->id)->phone === $driver->phone);
    [$code, , $r] = admin('GET', '/admin/driver/trash', [], $boss);
    check('the old trash page leads here', $code === 302 && str_contains((string)$r->headers->get('Location'), 'closed-accounts'));
    admin('DELETE', "/admin/closed-accounts/{$driver->id}", [], $boss);
    check('erasing now asks to tick the box', User::withTrashed()->find($driver->id)->phone === $driver->phone);
    check('a clerk cannot', admin('DELETE', "/admin/closed-accounts/{$driver->id}", ['sure' => '1'], $staff)[0] === 403);
    admin('DELETE', "/admin/closed-accounts/{$driver->id}", ['sure' => '1'], $boss);
    $car = DB::table('vehicles')->where('driver_id', $driver->id)->first();
    check('then the driver is erased, and the car', User::withTrashed()->find($driver->id)->phone === null && $car->licence_plate_number === 'Erased' && $car->deleted_at, $car);
    $broken = array_diff($open('customer', $rider2), $riderBefore);
    check('every page of the customer still opens', $broken === [], $broken);
    $broken = array_diff($openAdmin(), $adminBefore);
    check('and of staff', $broken === [], $broken);

    // 8. In French.
    app()->setLocale('fr');
    $words = [translate('Your account cannot be closed yet.'), translate('A trip is not finished.'), AccountClosing::waitWords('money_back'), translate('Remove completely (recommended)')];
    app()->setLocale('en');
    check('in French too', $words[0] !== 'Your account cannot be closed yet.' && $words[1] !== 'A trip is not finished.' && $words[2] !== 'A deposit is to be sent back' && $words[3] !== 'Remove completely (recommended)', $words);
});
