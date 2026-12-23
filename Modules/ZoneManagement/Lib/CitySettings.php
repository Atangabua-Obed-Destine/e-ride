<?php

namespace Modules\ZoneManagement\Lib;

use Modules\ZoneManagement\Entities\City;

/**
 * A setting as it is in one city: the city's own value, else the same one everywhere as today.
 * And which services are on in a city.
 */
class CitySettings
{
    /** The settings a city may have for itself, with what they are when the city says nothing. */
    public const KEYS = [
        'search_km' => 'How far from the pickup drivers are asked, at most (km)',
        'search_first_km' => 'How far the first drivers asked may be (km)',
        'completion_radius_m' => 'How close to the destination a driver may end the ride (metres)',
        'food_max_km' => 'The furthest a food or shop order is delivered (km)',
        'explore_km' => 'How far Explore looks around the customer (km)',
        'support_phone' => 'Support phone number for this city',
        'support_whatsapp' => 'Support WhatsApp number for this city',
        'emergency_note' => 'What Explore says about emergencies in this city',
        'neighbourhoods' => 'Neighbourhoods, one per line',
        'landmark' => 'Homes show their distance to this place',
        'visiting_drivers' => 'Drivers from another city: allowed or approval',
    ];

    /** Services a city can switch. Rides, parcels, food and moves also need the city to be open. */
    public const SERVICES = ['ride', 'parcel', 'move', 'food', 'emergency', 'market', 'jobs', 'bus', 'hotels', 'homes', 'explore', 'tours'];
    /** These need drivers, so they start when the city opens. The others work anywhere. */
    public const NEED_DRIVERS = ['ride', 'parcel', 'move', 'food', 'emergency'];

    public static function get(string $key, ?array $city, mixed $default = null): mixed
    {
        $value = Cities::area($city)['settings'][$key] ?? null;
        if ($city && in_array($key, ['neighbourhoods', 'landmark'], true)) {
            $value = $city['settings'][$key] ?? $value;
        }
        return $value === null || $value === '' ? $default : $value;
    }

    /**
     * Is this service on in this city for this person? Without a city (no list yet, or open
     * country): the services that need no drivers. $tester: may use a city being prepared.
     */
    public static function on(string $service, ?array $city, bool $tester = false): bool
    {
        if (!$city) {
            return !Cities::all() || !in_array($service, self::NEED_DRIVERS, true);
        }
        $area = Cities::area($city);
        if (($area['services'][$service] ?? true) === false) {
            return false;
        }
        return !in_array($service, self::NEED_DRIVERS, true)
            || $area['status'] === City::OPEN || ($tester && $area['status'] !== City::LISTED && $area['zone_id']);
    }

    /** @return array<string, bool> every service in this city */
    public static function services(?array $city, bool $tester = false): array
    {
        return collect(self::SERVICES)->mapWithKeys(fn($s) => [$s => self::on($s, $city, $tester)])->all();
    }
}
