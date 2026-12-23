<?php

namespace App\Lib;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * E-Ride's own route engine (OSRM with the OpenStreetMap roads of Cameroon), when one runs:
 * real road distances without Google. Its address is services.route_engine.url; without it,
 * or when it does not answer in 2 seconds, null.
 */
class RouteEngine
{
    /** @param array[] $points [[lat, lng], ...] the start, the stops, the end. In getRoutes()'s raw shape. */
    public static function route(array $points, float $speedKmh): ?array
    {
        $url = rtrim((string)config('services.route_engine.url'), '/');
        if ($url === '' || count($points) < 2 || Cache::has('route_engine_paused')) {
            return null;
        }
        try {
            $path = implode(';', array_map(fn($p) => round((float)$p[1], 6) . ',' . round((float)$p[0], 6), $points));
            $response = Http::connectTimeout(1)->timeout(2)->get("$url/route/v1/driving/$path", ['overview' => 'full', 'geometries' => 'polyline']);
            $route = $response->json('routes.0');
            if (!$response->successful() || !$route || ($route['distance'] ?? 0) <= 0) {
                return null;
            }
            // OSRM drives as on an empty road; the time here is at the speed trips really make in this city.
            $seconds = (int)max(round($route['distance'] / 1000 / max(5, $speedKmh) * 3600), round((float)($route['duration'] ?? 0)));
            return ['distance_m' => (int)round($route['distance']), 'duration_sec' => $seconds, 'duration_in_traffic_sec' => $seconds,
                'encoded_polyline' => $route['geometry'] ?? null, 'engine' => true];
        } catch (Throwable) {
            Cache::put('route_engine_paused', 1, 30);
            return null;
        }
    }
}
