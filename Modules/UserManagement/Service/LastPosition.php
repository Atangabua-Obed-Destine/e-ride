<?php

namespace Modules\UserManagement\Service;

use Illuminate\Support\Facades\DB;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Entities\UserLastLocation;
use Modules\ZoneManagement\Lib\Cities;

/**
 * Where a person was last seen. The ride area and the city come from the position itself:
 * a phone that still names the area it started in (a driver who drove from Bamenda to Douala)
 * is in the area where it stands.
 */
class LastPosition
{
    /** Keeps it; returns the row, or null when the numbers are not a position. */
    public static function keep(User $user, float|string|null $lat, float|string|null $lng): ?UserLastLocation
    {
        if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180 || ((float)$lat == 0 && (float)$lng == 0)) {
            return UserLastLocation::where('user_id', $user->id)->first();
        }
        $zone = Cities::zoneAt($lat, $lng);
        $city = Cities::at($lat, $lng);
        $row = UserLastLocation::where('user_id', $user->id)->first() ?? new UserLastLocation(['user_id' => $user->id]);
        $row->forceFill([
            'type' => $user->user_type === DRIVER ? DRIVER : CUSTOMER,
            'latitude' => round((float)$lat, 7),
            'longitude' => round((float)$lng, 7),
            'zone_id' => $zone['id'] ?? null,
            'city_id' => $city['id'] ?? null,
        ]);
        $cityChanged = $row->exists && $row->isDirty('city_id');
        $row->isDirty() ? $row->save() : $row->touch(); // standing still is still "seen now"
        if ($city && (int)$user->city_id !== $city['id']) {
            // Not through the model: a position is no change of the profile (no log line each time).
            DB::table('users')->where('id', $user->id)->update(['city_id' => $city['id']]);
            $user->setRawAttributes(['city_id' => $city['id']] + $user->getAttributes(), true);
        }
        if ($cityChanged && $user->user_type === DRIVER) {
            event(new \Modules\ZoneManagement\Events\DriverChangedCity((string)$user->id, $city['id'] ?? null));
        }
        return $row;
    }
}
