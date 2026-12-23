<?php

namespace Modules\TripManagement\Lib;

use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;

/** How drivers are looked for: per city (City settings), else these. */
class SearchSettings
{
    /** Drivers asked at once, and seconds before the next ones are. */
    public const BATCH = 8;
    public const EVERY_SECONDS = 20;
    /** Everybody near at once: emergencies, trucks, rides booked ahead. */
    public const BATCH_ALL = 40;
    /** A phone seen in the last minutes is here; within the hour, probably; within the hours, maybe. */
    public const FRESH_MINUTES = 5;
    public const RECENT_MINUTES = 60;
    public const SILENT_HOURS = 6;
    /** From the pickup, when neither the city nor the admin says (km). */
    private const FIRST_KM = 2.0;
    private const MAX_KM = 15.0;
    /** The global "search radius" field came with 10000 (km!): beyond this it was never meant. */
    private const SANE_KM = 60;

    public static function maxKm(?string $zoneId): float
    {
        $global = (float)(get_cache('search_radius') ?? 0);
        return max(1.0, (float)CitySettings::get('search_km', Cities::ofZone($zoneId), $global > 0 && $global <= self::SANE_KM ? $global : self::MAX_KM));
    }

    public static function firstKm(?string $zoneId): float
    {
        return min(self::maxKm($zoneId), max(0.5, (float)CitySettings::get('search_first_km', Cities::ofZone($zoneId), self::FIRST_KM)));
    }

    /** How far each round reaches: 2, 4, 8, ... up to the most. @return float[] */
    public static function steps(?string $zoneId): array
    {
        $max = self::maxKm($zoneId);
        $steps = [];
        for ($km = self::firstKm($zoneId); $km < $max; $km *= 2) {
            $steps[] = round($km, 1);
        }
        $steps[] = $max;
        return $steps;
    }
}
