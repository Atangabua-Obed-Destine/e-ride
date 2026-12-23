<?php
/*
 * System health: what is down is seen, head office is rung once after three minutes and again
 * when it is back, a fallback at work is not an alarm, and the outside check says one word.
 * Rolled back. Run from anywhere: php tests/Retries/health_test.php
 */
require __DIR__ . '/../Support/boot.php';

use App\Lib\GoogleMaps;
use App\Lib\Health;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\UserManagement\Entities\User;

run(function () {
    Http::fake(fn() => Http::response(['name' => 'x', 'access_token' => 't', 'expires_in' => 3600]));
    Cache::flush();
    $part = fn(string $key) => collect(Health::check())->firstWhere('key', $key);
    $notes = fn() => DB::table('admin_notifications')->where('model', 'health')->pluck('message')->all();
    DB::table('admin_notifications')->where('model', 'health')->delete();

    [$code, $b] = api('GET', '/health');
    check('before the first round: down, said to an outside watcher', $code === 503 && $b === ['status' => 'down'], [$code, $b]);
    Health::tick();
    [$code, $b] = api('GET', '/health');
    check('after it: ok, and nothing more', $code === 200 && $b === ['status' => 'ok'], [$code, $b]);

    check('pushes are fine', $part('push')['level'] === 'ok');
    Health::push(false, '401');
    check('Google refusing pushes: down', $part('push')['level'] === 'down' && str_contains($part('push')['text'], '401'), $part('push'));
    Health::tick();
    check('nobody is rung at the first sign', $notes() === [], $notes());
    $this_ = Cache::get('eride_health');
    $this_['since']['push']['at'] = time() - 200;
    Cache::put('eride_health', $this_, 600);
    Health::tick();
    Health::tick();
    check('three minutes later: head office, once', count($notes()) === 1 && str_contains($notes()[0], 'Push messages is down'), $notes());
    [$code] = api('GET', '/health');
    check('the site itself still answers: the outside check stays ok', $code === 200, $code);
    check('on the to-do list', Health::problems() === 1, Health::problems());
    Health::push(true);
    Health::tick();
    check('back: said too', count($notes()) === 2 && str_contains(collect($notes())->last(), 'is back'), $notes());

    Cache::put('google_error:routes', ['at' => time(), 'why' => '403 PERMISSION_DENIED'], 600);
    check('Google Maps away: a warning, its fallback works', $part('google')['level'] === 'warn' && str_contains($part('google')['text'], 'routes'), $part('google'));

    $old = Cache::get('eride_health');
    $old['at'] = time() - 400;
    Cache::put('eride_health', $old, 600);
    [$code] = api('GET', '/health');
    check('the scheduler stopped: down', $code === 503 && Health::problems() === 1, $code);
    Health::tick();
    $boss = User::where('user_type', 'super-admin')->first() ?? person('Head Office', 'super-admin');
    Illuminate\Support\Facades\Auth::shouldUse('web');
    [$code, $html] = admin('GET', '/admin/system-health', [], $boss);
    check('the page shows every part', $code === 200 && str_contains($html, 'Push messages') && str_contains($html, 'Disk space'), $code);
    [$code] = admin('GET', '/admin/system-health', [], person('Clerk', 'admin-employee'));
    check('not for staff without the right', $code === 403, $code);
});
