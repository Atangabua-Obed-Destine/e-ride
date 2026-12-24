<?php
/*
 * The driver's online switch says the truth: opening the app never changes it, a tap always gives
 * what the app shows, asked twice it stays, an older app still switches, a driver just online with an
 * old position is not put offline, the day's hours never count below zero, and a paused driver gets
 * an empty list, not an error. Rolled back.
 *   php tests/Rides/driver_online_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\UserManagement\Entities\TimeTrack;
use Modules\UserManagement\Service\DriverPresence;

run(function () {
    Http::fake();
    onlyTestZones();
    testZone('Bamenda', 5.96, 10.155, 14);
    $driver = driverAt('Fon', 5.961, 10.151);
    $row = fn() => DB::table('driver_details')->where('user_id', $driver->id)->first();
    $set = fn(array $v) => DB::table('driver_details')->where('user_id', $driver->id)->update($v);
    $ask = fn(array $d = []) => api('POST', '/api/driver/update-online-status', $d, $driver);
    $day = fn() => api('GET', '/api/driver/time-tracking', [], $driver);
    $track = fn() => TimeTrack::where('user_id', $driver->id)->where('date', date('Y-m-d'))->latest()->first();

    $set(['is_online' => 0, 'availability_status' => 'unavailable']);
    [$c] = $day();
    check('the first opening of the day leaves an offline driver offline', $c === 200 && $row()->is_online == 0 && $track() && $track()->logs()->count() === 0, $row());
    [$c, $b] = $ask(['online' => 1]);
    check('the first tap of the day puts them online', $c === 200 && $row()->is_online == 1 && $row()->availability_status === 'available' && ($b['data']['is_online'] ?? null) === 1, $b);
    [$c, $b] = $ask(['online' => 1]);
    check('asked again (the answer was lost): still online', $c === 200 && $row()->is_online == 1 && ($b['data']['is_online'] ?? null) === 1 && $track()->logs()->count() === 1, $b);
    [$c, $b] = $ask(['online' => 0]);
    check('offline when they say so', $c === 200 && $row()->is_online == 0 && $row()->availability_status === 'unavailable', $b);
    $ask(['online' => 0]);
    check('asked again: still offline', $row()->is_online == 0);
    $ask();
    check('an app from before: the other state', $row()->is_online == 1);
    $ask();
    check('and back', $row()->is_online == 0);
    TimeTrack::where('user_id', $driver->id)->get()->each(fn($t) => $t->logs()->delete() || true);
    TimeTrack::where('user_id', $driver->id)->delete();
    $ask();
    check('an app from before, first call of the day: online', $row()->is_online == 1 && $track()->logs()->count() === 1, $row());
    TimeTrack::where('user_id', $driver->id)->get()->each(fn($t) => $t->logs()->delete() || true);
    TimeTrack::where('user_id', $driver->id)->delete();
    $day();
    check('online since before midnight: still online, the new day counts', $row()->is_online == 1 && $track()->logs()->count() === 1);

    DB::table('user_last_locations')->where('user_id', $driver->id)->update(['updated_at' => now()->subHours(9)]);
    $set(['is_online' => 0, 'updated_at' => now()->subHours(9)]);
    $ask(['online' => 1]);
    app(DriverPresence::class)->dropSilent();
    check('just online with an old position: not put offline', $row()->is_online == 1);
    $set(['updated_at' => now()->subHours(1)]);
    app(DriverPresence::class)->dropSilent();
    check('still silent later: offline', $row()->is_online == 0);

    $y = TimeTrack::create(['user_id' => $driver->id, 'date' => now()->subDay()->toDateString()]);
    $y->logs()->create(['online_at' => '12:10:52']);
    $day();
    check("yesterday's hours are yesterday's", $y->fresh()->total_online === 709 && $y->logs()->first()->offline_at === '23:59:59', $y->fresh()->toArray());
    $e = TimeTrack::where('user_id', $driver->id)->where('date', now()->subDay()->toDateString())->first();
    $e->logs()->delete();
    check('a day without any log is no error', $day()[0] === 200);

    $track()->forceFill(['total_online' => 100, 'total_driving' => 30, 'total_idle' => 999])->save();
    $track()->logs()->update(['offline_at' => '08:00:00']);
    [, $b] = $day();
    check('waiting time is the time online without a trip', ($b['data']['total_idle'] ?? null) === 70 && $b['data']['total_online'] === 100, $b['data'] ?? $b);

    $set(['is_online' => 1, 'is_paused' => 1]);
    [$c, $b] = api('GET', '/api/driver/ride/pending-ride-list?limit=10&offset=1', [], $driver);
    check('paused: an empty list, no error', $c === 200 && ($b['data'] ?? null) === [] && $b['total_size'] === 0, $b);
    $set(['is_online' => 0, 'is_paused' => 0]);
    [$c, $b] = api('GET', '/api/driver/ride/pending-ride-list?limit=10&offset=1', [], $driver);
    check('offline here: the list says so, the app puts its switch right', $c === 403 && ($b['response_code'] ?? '') === DRIVER_UNAVAILABLE_403['response_code'], $b);
});
