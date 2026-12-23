<?php

namespace Modules\TripManagement\Service;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\AdminModule\Entities\AdminNotification;
use Modules\TripManagement\Entities\TripRequest;
use Modules\ZoneManagement\Lib\Cities;
use Throwable;

/**
 * What E-Ride could not do, kept: a request nobody took, somebody asking for a ride where
 * E-Ride is not open, a trip to another city. It says where drivers are missing and which
 * city to open next. Three requests nobody took close together: staff are told, and drivers
 * who are offline near there are asked to come.
 */
class DemandGaps
{
    public const NO_DRIVER = 'no_driver';
    public const NOT_OPEN = 'not_open';
    public const BETWEEN = 'between';
    public const OUTSIDE = 'outside';

    /** Never in the way of the answer to the customer. */
    public static function note(string $kind, float $lat, float $lng, string $service = 'ride', ?string $userId = null, ?array $city = null, ?array $toCity = null, ?TripRequest $trip = null): void
    {
        try {
            $city ??= Cities::at($lat, $lng);
            // One person trying again is one person.
            if ($userId && DB::table('demand_gaps')->where('user_id', $userId)->where('kind', $kind)->where('created_at', '>', now()->subMinutes(30))->exists()) {
                return;
            }
            DB::table('demand_gaps')->insert(['kind' => $kind, 'service' => $service, 'city_id' => $city['id'] ?? null, 'to_city_id' => $toCity['id'] ?? null,
                'latitude' => round($lat, 7), 'longitude' => round($lng, 7), 'user_id' => $userId, 'trip_request_id' => $trip?->id, 'asked' => (int)($trip?->search_asked ?? 0), 'created_at' => now()]);
            if ($kind === self::NO_DRIVER) {
                self::shortOfDrivers($lat, $lng, $city);
            }
        } catch (Throwable $e) {
            Log::info('Demand not noted: ' . $e->getMessage());
        }
    }

    /** From RideArea's refusal of an estimate or a booking. */
    public static function refused(array $answer, float $lat, float $lng, string $service, ?string $userId): void
    {
        $code = $answer['response_code'] ?? '';
        $kind = ['city_not_open_403' => self::NOT_OPEN, 'between_cities_403' => self::BETWEEN, 'outside_area_403' => self::OUTSIDE, 'zone_404' => self::OUTSIDE][$code] ?? null;
        if ($kind) {
            self::note($kind, $lat, $lng, $service, $userId, null, Cities::get($answer['data']['to']['id'] ?? null));
        }
    }

    private static function shortOfDrivers(float $lat, float $lng, ?array $city): void
    {
        $near = DB::table('demand_gaps')->where('kind', self::NO_DRIVER)->where('created_at', '>', now()->subMinutes(30))
            ->whereBetween('latitude', [$lat - 0.03, $lat + 0.03])->whereBetween('longitude', [$lng - 0.03, $lng + 0.03])->count();
        $place = round($lat, 1) . ',' . round($lng, 1);
        if ($near < 3 || !Cache::add('short_of_drivers:' . $place, 1, 3600)) {
            return;
        }
        $where = addressAt($lat, $lng);
        AdminNotification::create(['model' => 'demand_gap', 'model_id' => (string)($city['id'] ?? 0), 'message' => 'No driver for 3 requests in 30 minutes: ' . mb_substr($where, 0, 120)]);
        app(\Modules\UserManagement\Service\DriverPresence::class)->callNear($lat, $lng, $where);
    }
}
