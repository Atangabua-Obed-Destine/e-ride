<?php
/*
 * No open doors: every route that changes something without a sign-in is on a short, known
 * list, and the routes that once let strangers in are gone for good.
 * Reads the route table only. Run from anywhere: php tests/Security/open_doors_test.php
 */
putenv('CACHE_DRIVER=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$pass = $fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail) . ']' : '') . "\n";
}

$routes = collect(app('router')->getRoutes()->getRoutes());

// Gone: they signed strangers in (even as super-admin), rewrote settings or withdrawals.
foreach (['admin/auth/external-login-from-mart', 'api/customer/auth/external-login', 'api/customer/auth/external-registration',
             'api/store-configurations', 'api/get-external-configurations', 'api/customer/external-update-data',
             'api/customer/wallet/transfer-e-ride-from-mart', 'update-data-test', 'sms-test', 'firebase-gen', 'sender', 'trigger',
             'test', 'test-connection'] as $uri) {
    check('gone: /' . $uri, $routes->filter(fn($r) => trim($r->uri(), '/') === $uri)->isEmpty());
}

// Everything that writes without a sign-in: known, and each has its own check inside.
$known = [
    '#^_debugbar/#', '#^_ignition/#',                         // off in production (APP_DEBUG=false)
    '#^_site/#',                                               // shop websites: own sign-in, throttled
    '#^admin/auth/login$#', '#^oauth/token$#',
    '#^api/channel/posinnova/v1/#',                            // the POS key is checked in the controller
    '#^api/(customer|driver)/auth/#',                          // sign-in and sign-up themselves
    '#^api/customer/banner/update-redirection-count$#',
    '#^api/customer/config/get-routes$#',
    '#^api/user/(get|store)-live-location$#', '#^api/user/read-notification$#', // the caller is checked in the controller
    '#^bus/(d/[^/]+/seats|login|logout|register|register/code)$#', '#^bus/(fapshi/\{code\}|whatsapp/webhook)$#',
    '#^bus/(d/\{id\}/request|t/\{code\}/(cancel|pay))$#',     // BusWebAuth
    '#^newsletter-subscription$#',
    '#^delete-account(/check)?$#',                             // the phone number and the password are checked, throttled
    '#^payment/#', '#^store/fapshi/\{code\}$#',                // providers: verified with the provider
    '#^partner/#', '#^livewire/#',
    '#^\{nowhere\}$#',                                        // only ever answers 404
];
$signedIn = '#auth:|Authenticate|AdminMiddleware|Partner|BusCompany|PosAuth|LedgerBooks#';
$open = $routes->filter(function ($r) use ($signedIn, $known) {
    if (!array_intersect($r->methods(), ['POST', 'PUT', 'PATCH', 'DELETE'])) {
        return false;
    }
    if (preg_match($signedIn, implode(' ', array_map(fn($m) => is_string($m) ? $m : 'Closure', app('router')->gatherRouteMiddleware($r))))) {
        return false;
    }
    foreach ($known as $k) {
        if (preg_match($k, $r->uri())) {
            return false;
        }
    }
    return true;
})->map(fn($r) => implode('|', $r->methods()) . ' ' . $r->uri())->values()->all();
check('no new route changes things without a sign-in', $open === [], $open);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
