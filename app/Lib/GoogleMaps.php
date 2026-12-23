<?php

namespace App\Lib;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Every call to Google Maps goes through here, so that Google being slow, refusing or gone
 * never stops E-Ride: short waits, no exception, and after three failures in a row Google is
 * left alone for a minute (each customer would otherwise wait for it again). The caller gets
 * null and uses its own fallback: landmarks, the route engine, the estimate.
 */
class GoogleMaps
{
    private const FAILURES = 3;
    private const PAUSE = 60;

    /**
     * $service: routes, search, geocode (each has its own pause). $ask gets a ready request.
     * @param callable(PendingRequest): Response $ask
     */
    public static function ask(string $service, callable $ask, int $seconds = 5): ?Response
    {
        if (Cache::has('google_paused:' . $service)) {
            return null;
        }
        try {
            $response = $ask(Http::connectTimeout(3)->timeout($seconds));
            // Google says "no" with 200 on its older services (status: REQUEST_DENIED, OVER_QUERY_LIMIT).
            $said = (string)($response->json('status') ?? '');
            if ($response->successful() && !in_array($said, ['REQUEST_DENIED', 'OVER_QUERY_LIMIT', 'OVER_DAILY_LIMIT', 'UNKNOWN_ERROR'], true)) {
                Cache::forget('google_failed:' . $service);
                Cache::put('google_ok:' . $service, time(), 86400 * 7);
                return $response;
            }
            // A question Google understood and has no answer to is not an outage.
            if (in_array($response->status(), [400, 404], true)) {
                return $response;
            }
            self::failed($service, $response->status() . ' ' . ($said ?: (string)($response->json('error.status') ?? '')));
        } catch (Throwable $e) {
            self::failed($service, 'unreachable: ' . class_basename($e));
        }
        return null;
    }

    /** For the health page: when each service last worked, and whether it is paused now. */
    public static function state(): array
    {
        return collect(['routes', 'search', 'geocode'])->mapWithKeys(fn($s) => [$s => [
            'paused' => Cache::has('google_paused:' . $s), 'last_ok' => Cache::get('google_ok:' . $s), 'last_error' => Cache::get('google_error:' . $s)]])->all();
    }

    private static function failed(string $service, string $why): void
    {
        $n = (int)Cache::get('google_failed:' . $service, 0) + 1;
        Cache::put('google_failed:' . $service, $n, 300);
        Cache::put('google_error:' . $service, ['at' => time(), 'why' => $why], 86400 * 7);
        if ($n >= self::FAILURES) {
            Cache::put('google_paused:' . $service, 1, self::PAUSE);
        }
        if (Cache::add('google_logged:' . $service, 1, 600)) {
            Log::warning("Google $service failed, E-Ride's own fallback is used (logged once per 10 minutes): $why");
        }
    }
}
