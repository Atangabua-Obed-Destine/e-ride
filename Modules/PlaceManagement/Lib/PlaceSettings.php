<?php

namespace Modules\PlaceManagement\Lib;

use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;

/** Places to stay settings (sidebar Hotels & Stays > Settings), with defaults. */
class PlaceSettings
{
    public static function all(): array
    {
        $get = fn(string $key, $default) => businessConfig($key, PLACE_SETTINGS)?->value ?? $default;
        return [
            'status' => (string)$get('stay_status', '0') === '1',
            'label' => (string)$get('stay_label', 'Hotels'),
            'google_status' => (string)$get('stay_google_status', '1') === '1',
            'radius_km' => (float)$get('stay_radius_km', 10),
            'min_reviews' => (int)$get('stay_min_reviews', 5),
            'search_cap' => (int)$get('stay_google_search_cap', 1000),
            'photo_cap' => (int)$get('stay_google_photo_cap', 1000),
            'explore_label' => (string)$get('explore_label', 'Explore Bamenda'),
            'emergency_note' => (string)$get('explore_emergency_note', ''),
        ];
    }

    public static function enabled(): bool
    {
        return self::all()['status'];
    }

    /**
     * "Explore Douala": the city the person is in. The admin's own words are kept; a city in them
     * ("Explore Bamenda") is replaced by theirs, and left out when we do not know where they are.
     */
    public static function label(?array $city, string $language = 'en'): string
    {
        $words = trim(self::all()['explore_label']) ?: 'Explore';
        $written = Cities::find($words);
        if (!$written) {
            return Cities::all() && !$city ? preg_replace('/\s+Bamenda$/i', '', $words) : $words;
        }
        $verb = trim(preg_replace('/\s+/', ' ', str_ireplace([$written['name'], (string)$written['name_fr'] ?: $written['name']], '', $words))) ?: 'Explore';
        if ($language === 'fr' && strcasecmp($verb, 'Explore') === 0) {
            $verb = 'Explorer';
        }
        return trim($verb . ' ' . (Cities::label($city, $language) ?? ''));
    }

    /** How far Explore looks, and what it says about emergencies, in this city. */
    public static function radiusKm(?array $city): float
    {
        return max(1.0, (float)CitySettings::get('explore_km', $city, self::all()['radius_km']));
    }

    public static function emergencyNote(?array $city): string
    {
        return (string)CitySettings::get('emergency_note', $city, self::all()['emergency_note']);
    }
}
