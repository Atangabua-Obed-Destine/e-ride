<?php

namespace Modules\UserManagement\Service;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\TripManagement\Lib\SearchSettings;
use Modules\UserManagement\Entities\User;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;
use Throwable;

/**
 * Drivers who are there and drivers who only seem to be: a phone silent for hours goes offline
 * (with a word to its driver), an offline driver is called when riders near them find nobody,
 * and one who arrives in another city learns whether E-Ride is open there and what it asks.
 */
class DriverPresence
{
    /** Online, but not heard of for 6 hours, and not on a trip: offline. @return int how many */
    public function dropSilent(): int
    {
        $silent = DB::table('driver_details as d')->join('user_last_locations as l', 'l.user_id', '=', 'd.user_id')
            ->where('d.is_online', 1)->whereIn('d.availability_status', ['available', 'on_bidding'])
            ->where('l.updated_at', '<', now()->subHours(SearchSettings::SILENT_HOURS))
            // Just gone online: their position is still the old one until the phone finds itself.
            ->where(fn($q) => $q->whereNull('d.updated_at')->orWhere('d.updated_at', '<', now()->subMinutes(30)))
            ->whereNotExists(fn($q) => $q->select(DB::raw(1))->from('trip_requests as t')->whereColumn('t.driver_id', 'd.user_id')
                ->whereIn('t.current_status', [ACCEPTED, OUT_FOR_PICKUP, ONGOING, RETURNING])->whereNull('t.deleted_at'))
            ->limit(200)->pluck('d.user_id');
        foreach ($silent as $id) {
            DB::table('driver_details')->where('user_id', $id)->update(['is_online' => 0, 'availability_status' => 'unavailable', 'went_silent_at' => now()]);
            $this->push(User::find($id), 'You are offline now', 'E-Ride has not heard from your phone for a few hours. Open the app and go online to get requests.', 'driver_silent');
        }
        return $silent->count();
    }

    /**
     * How many rides and parcels a driver carries is kept as a count, and a trip that ended badly
     * could leave it too high: the driver then gets fewer requests, or none, for good. Put back to
     * the trips they really have. Only lowered, and not while something is happening.
     */
    public function healCounts(): int
    {
        $healed = 0;
        foreach (DB::table('driver_details')->where(fn($q) => $q->where('ride_count', '>', 0)->orWhere('parcel_count', '>', 0))->where(fn($q) => $q->whereNull('updated_at')->orWhere('updated_at', '<', now()->subMinutes(15)))->get(['user_id', 'ride_count', 'parcel_count']) as $d) {
            $live = DB::table('trip_requests')->where('driver_id', $d->user_id)->whereNull('deleted_at')->whereIn('current_status', [ACCEPTED, OUT_FOR_PICKUP, ONGOING, RETURNING])
                ->selectRaw('type, COUNT(*) n')->groupBy('type')->pluck('n', 'type');
            $new = ['ride_count' => min((int)$d->ride_count, (int)($live[RIDE_REQUEST] ?? 0)), 'parcel_count' => min((int)$d->parcel_count, (int)($live[PARCEL] ?? 0))];
            if ($new['ride_count'] !== (int)$d->ride_count || $new['parcel_count'] !== (int)$d->parcel_count) {
                DB::table('driver_details')->where('user_id', $d->user_id)->update($new);
                $healed++;
            }
        }
        return $healed;
    }

    /** Riders near here found nobody: offline drivers seen around lately are asked to come, at most twice a day each, by day. */
    public function callNear(float $lat, float $lng, string $where): int
    {
        if (now()->hour < 6 || now()->hour >= 22) {
            return 0;
        }
        $d = 5 / 110.5;
        $ids = DB::table('driver_details as d')->join('user_last_locations as l', 'l.user_id', '=', 'd.user_id')->join('users as u', 'u.id', '=', 'd.user_id')
            ->where('u.is_active', 1)->where('d.is_online', 0)->where('d.is_paused', 0)->whereNotNull('u.fcm_token')->whereNull('u.deleted_at')
            ->whereBetween('l.latitude', [$lat - $d, $lat + $d])->whereBetween('l.longitude', [$lng - $d, $lng + $d])
            ->where('l.updated_at', '>', now()->subDays(7))
            ->where(fn($q) => $q->whereNull('d.nudged_at')->orWhere('d.nudged_at', '<', now()->subHours(6)))
            ->limit(30)->pluck('d.user_id');
        foreach ($ids as $id) {
            DB::table('driver_details')->where('user_id', $id)->update(['nudged_at' => now()]);
            $this->push(User::find($id), 'Riders are looking for you', 'People near {place} cannot find a driver right now. Go online to take them.', 'drivers_wanted', ['place' => preg_replace('/^(Near|Près de) |, Cameroon$/u', '', $where)]);
        }
        return $ids->count();
    }

    /** The driver's phone is in another city. Told once per city, when it is really another one. */
    public function arrived(string $driverId, ?int $cityId): void
    {
        $details = DB::table('driver_details')->where('user_id', $driverId)->first(['home_city_id', 'told_city_id', 'is_online']);
        $area = Cities::area(Cities::get($cityId));
        if (!$details || !$area) {
            return;
        }
        if (!$details->home_city_id) {
            DB::table('driver_details')->where('user_id', $driverId)->update(['home_city_id' => $cityId]);
            return;
        }
        $before = Cities::area(Cities::get($details->told_city_id ?? $details->home_city_id));
        if ($before && $before['id'] === $area['id']) {
            return;
        }
        DB::table('driver_details')->where('user_id', $driverId)->update(['told_city_id' => $cityId]);
        if (!$details->is_online) {
            return;
        }
        $driver = User::find($driverId);
        $name = ['city' => Cities::label($area, $driver?->current_language_key)];
        [$title, $text] = match (true) {
            $area['status'] !== City::OPEN => ['You are in {city}', 'E-Ride is not open in {city} yet, so there are no requests here. They start again when you are back.'],
            !self::mayWork($driverId, $area['zone_id']) => ['You are in {city}', 'E-Ride is open in {city}. To work here, send the papers this city asks for in the app.'],
            default => ['You are in {city}', 'E-Ride is open in {city}: you get the requests around you.'],
        };
        $this->push($driver, $title, $text, 'driver_city', $name);
    }

    /** May this driver take trips in this ride area: always at home, elsewhere as the city says. */
    public static function mayWork(string $driverId, ?string $zoneId): bool
    {
        $city = Cities::ofZone($zoneId);
        if (!$city || CitySettings::get('visiting_drivers', $city, 'allowed') !== 'approval') {
            return true;
        }
        return DB::table('driver_details')->where('user_id', $driverId)->whereIn('home_city_id', Cities::together($city))->exists()
            || DB::table('driver_city_permits')->where('driver_id', $driverId)->where('city_id', $city['area_id'])->where('status', 'approved')
                ->where(fn($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', today()->toDateString()))->exists();
    }

    /** Ride areas closed to this driver. @return string[] */
    public static function closedAreas(string $driverId): array
    {
        return collect(Cities::open())->filter(fn($c) => $c['zone_id'] && !self::mayWork($driverId, $c['zone_id']))->pluck('zone_id')->values()->all();
    }

    private function push(?User $driver, string $title, string $text, string $action, array $replace = []): void
    {
        if (!$driver) {
            return;
        }
        try {
            $lang = $driver->current_language_key;
            sendDeviceNotification(fcm_token: $driver->fcm_token, title: translate(key: $title, replace: $replace, locale: $lang), description: translate(key: $text, replace: $replace, locale: $lang),
                status: 1, notification_type: 'driver', action: $action, user_id: $driver->id);
        } catch (Throwable $e) {
            Log::info('Driver not told: ' . $e->getMessage());
        }
    }
}
