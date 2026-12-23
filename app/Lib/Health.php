<?php

namespace App\Lib;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Is E-Ride well? Each part is checked every minute (eride:health): the result is on the admin's
 * System health page, /health says it to an outside watcher in one word, and head office is rung
 * when something that stops work has been down for three minutes, once, and again when it is back.
 */
class Health
{
    private const KEY = 'eride_health';
    /** The scheduler has not run for this long: nothing below can be trusted. */
    private const STALE = 180;

    /** @return array<int, array{key:string,name:string,level:string,text:string}> level: ok, warn (a fallback is at work), down */
    public static function check(): array
    {
        $out = [];
        $add = function (string $key, string $name, callable $look) use (&$out) {
            try {
                [$level, $text] = $look();
            } catch (Throwable $e) {
                [$level, $text] = ['down', mb_substr($e->getMessage(), 0, 160)];
            }
            $out[] = compact('key', 'name', 'level', 'text');
        };

        $add('database', 'Database', function () {
            $start = microtime(true);
            DB::selectOne('select 1');
            $ms = (int)round((microtime(true) - $start) * 1000);
            return [$ms > 500 ? 'warn' : 'ok', $ms . ' ms'];
        });
        $add('cache', 'Cache', function () {
            Cache::put('health_probe', $v = (string)random_int(1, 999999), 60);
            return Cache::get('health_probe') === $v ? ['ok', ''] : ['down', 'What is written is not read back'];
        });
        $add('websocket', 'Live connection', fn() => checkReverbConnection() ? ['ok', ''] : ['warn', 'Down: phones ask the server instead, and get pushes']);
        $add('push', 'Push messages', function () {
            $last = Cache::get('fcm_last');
            if (!$last) {
                return ['ok', 'None sent lately'];
            }
            return [$last['ok'] ? 'ok' : 'down', ($last['ok'] ? 'Last one went' : 'Google refuses them: ' . ($last['why'] ?? '')) . ', ' . now()->setTimestamp($last['at'])->diffForHumans()];
        });
        $add('google', 'Google Maps', function () {
            $bad = collect(GoogleMaps::state())->filter(fn($s) => $s['last_error'] && ($s['last_error']['at'] ?? 0) > max((int)$s['last_ok'], time() - 86400));
            return $bad->isEmpty() ? ['ok', ''] : ['warn', $bad->map(fn($s, $k) => $k . ': ' . $s['last_error']['why'])->implode('; ') . '. Landmarks and estimates are used'];
        });
        $add('route_engine', "E-Ride's own route engine", fn() => !env('ROUTE_ENGINE_URL') ? ['ok', 'Not installed yet: estimates are used when Google refuses']
            : (Http::connectTimeout(2)->timeout(4)->get(rtrim((string)env('ROUTE_ENGINE_URL'), '/') . '/route/v1/driving/10.1517,5.9614;10.16,5.97?overview=false')->successful() ? ['ok', ''] : ['warn', 'No answer: estimates are used']));
        $add('payments', 'Mobile Money (Fapshi)', function () {
            // Payments begun lately that never got an answer at all.
            $rows = DB::table('fapshi_transactions')->where('created_at', '>', now()->subHours(6))->selectRaw('COUNT(*) n, SUM(CASE WHEN status IN (\'SUCCESSFUL\') THEN 1 ELSE 0 END) done')->first();
            return (int)$rows->n >= 5 && (int)$rows->done === 0 ? ['warn', $rows->n . ' payments begun in 6 hours, none finished'] : ['ok', (int)$rows->done . ' of ' . (int)$rows->n . ' in the last 6 hours'];
        });
        $add('disk', 'Disk space', function () {
            $free = @disk_free_space(storage_path());
            $total = @disk_total_space(storage_path());
            $gb = $free / 1073741824;
            return [$gb < 1.5 ? 'down' : ($gb < 6 ? 'warn' : 'ok'), round($gb, 1) . ' GB free' . ($total ? ' (' . round($free / $total * 100) . '%)' : '')];
        });
        $add('backup', 'Database copy', function () {
            $last = collect(glob(storage_path('backups') . '/eride-*.sql.gz') ?: [])->map(fn($f) => filemtime($f))->max();
            return !$last ? ['warn', 'No copy yet'] : [$last < time() - 30 * 3600 ? 'down' : 'ok', now()->setTimestamp($last)->diffForHumans()];
        });
        $add('phones', 'Drivers reporting', function () {
            $online = DB::table('driver_details')->where('is_online', 1)->count();
            $fresh = DB::table('driver_details')->where('is_online', 1)->join('user_last_locations', 'user_last_locations.user_id', '=', 'driver_details.user_id')->where('user_last_locations.updated_at', '>', now()->subMinutes(5))->count();
            return [$online >= 5 && $fresh === 0 ? 'down' : 'ok', "$fresh of $online online drivers heard in 5 minutes"];
        });
        return $out;
    }

    /** One round: looks, keeps the result, rings when needed. */
    public static function tick(): array
    {
        $parts = self::check();
        $before = Cache::get(self::KEY)['since'] ?? [];
        $since = [];
        foreach ($parts as $p) {
            if ($p['level'] === 'down') {
                $since[$p['key']] = $before[$p['key']] ?? ['at' => time(), 'told' => false];
                if (!$since[$p['key']]['told'] && $since[$p['key']]['at'] <= time() - 170) {
                    self::tell('E-Ride: ' . $p['name'] . ' is down', $p['text']);
                    $since[$p['key']]['told'] = true;
                }
            } elseif ($before[$p['key']]['told'] ?? false) {
                self::tell('E-Ride: ' . $p['name'] . ' is back', $p['text']);
            }
        }
        Cache::put(self::KEY, ['at' => time(), 'parts' => $parts, 'since' => $since], 86400);
        return $parts;
    }

    /** The last round: [at, parts, stale]. */
    public static function last(): array
    {
        $last = Cache::get(self::KEY);
        return ['at' => $last['at'] ?? null, 'parts' => $last['parts'] ?? [], 'stale' => !$last || $last['at'] < time() - self::STALE];
    }

    /** Down parts, for the admin's to-do list. */
    public static function problems(): int
    {
        $last = self::last();
        return $last['at'] === null ? 0 : ($last['stale'] ? 1 : collect($last['parts'])->where('level', 'down')->count());
    }

    /** What the last push did, for the page (Modules\PromotionManagement\Lib). */
    public static function push(bool $ok, string $why = ''): void
    {
        $was = Cache::get('fcm_last');
        // One dead phone is not an outage: written at most once a minute, and an old token does not count.
        if (!$was || $was['ok'] !== $ok || $was['at'] < time() - 60) {
            Cache::put('fcm_last', ['ok' => $ok, 'why' => $why, 'at' => time()], 86400);
        }
    }

    private static function tell(string $title, string $text): void
    {
        try {
            StaffAlert::ring(null, $title, $text, 'health', action: 'health');
            \Modules\AdminModule\Entities\AdminNotification::create(['model' => 'health', 'model_id' => '0', 'message' => mb_substr($title . ': ' . $text, 0, 190)]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
