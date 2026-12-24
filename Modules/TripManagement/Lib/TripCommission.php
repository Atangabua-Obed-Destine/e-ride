<?php

namespace Modules\TripManagement\Lib;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\ZoneManagement\Service\CityBroadcast;

/**
 * E-Ride's percentage of a trip, and changing it: drivers are told at once, the new one starts on
 * the day that was said, and a trip a driver had already accepted keeps the old one.
 */
class TripCommission
{
    public const DAYS = 7; // proposed notice

    private const NEXT = 'trip_commission_next';

    public static function current(): float
    {
        return (float)(get_cache('trip_commission') ?? 0);
    }

    /** What applies to this trip: the one promised to its driver, else today's. */
    public static function forTrip(object $trip): float
    {
        return $trip->commission_percent !== null && $trip->driver_id && $trip->commission_driver_id === $trip->driver_id
            ? (float)$trip->commission_percent : self::current();
    }

    /** @return array{percent: float, from: string, said_at: string}|null the change to come */
    public static function next(): ?array
    {
        $next = businessConfig(self::NEXT, self::NEXT)?->value;
        return is_array($next) && isset($next['percent'], $next['from']) ? $next : null;
    }

    /** Asked by staff. More for E-Ride: tomorrow at the soonest. Less: today is allowed. */
    public static function change(float $percent, ?string $from, ?string $by = null): void
    {
        $now = self::current();
        $day = Carbon::parse($from ?: today()->addDays(self::DAYS))->startOfDay();
        $first = $percent > $now ? today()->addDay() : today();
        $day = $day->lt($first) ? $first : $day;
        self::save(['percent' => $percent, 'from' => $day->toDateString(), 'said_at' => now()->toIso8601String(), 'by' => $by]);
        self::tell(fn($lang) => [
            translate(key: 'E-Ride commission changes', locale: $lang),
            translate(key: 'From {date} it is {new}% of a trip, instead of {old}%. Trips you accept before that day keep {old}%.', replace: ['date' => $day->copy()->locale($lang ?: 'en')->isoFormat('D MMMM YYYY'), 'new' => self::words($percent), 'old' => self::words($now)], locale: $lang),
        ]);
        self::tick();
    }

    /** The change is called off, and drivers are told. */
    public static function keep(): void
    {
        if (!self::next()) {
            return;
        }
        self::save(null);
        $now = self::words(self::current());
        self::tell(fn($lang) => [
            translate(key: 'E-Ride commission does not change', locale: $lang),
            translate(key: 'It stays at {old}% of a trip.', replace: ['old' => $now], locale: $lang),
        ]);
    }

    /** Every few minutes: the day has come. */
    public static function tick(): bool
    {
        $next = self::next();
        if (!$next || Carbon::parse($next['from'])->startOfDay()->isFuture()) {
            return false;
        }
        DB::transaction(function () use ($next) {
            // Accepted and not paid yet: what the driver was told when accepting still counts.
            DB::table('trip_requests')->whereNotNull('driver_id')->where('payment_status', '!=', PAID)
                ->where(fn($q) => $q->whereNull('commission_percent')->orWhereNull('commission_driver_id')->orWhereColumn('commission_driver_id', '!=', 'driver_id'))
                ->update(['commission_percent' => self::current(), 'commission_driver_id' => DB::raw('driver_id')]);
            self::put($next['percent']);
            self::save(null);
        });
        return true;
    }

    /** "12", "12.5" */
    public static function words(float $percent): string
    {
        return rtrim(rtrim(number_format($percent, 2, '.', ''), '0'), '.');
    }

    private static function put(float $percent): void
    {
        updateBusinessSetting(keyName: 'trip_commission', settingType: BUSINESS_SETTINGS, value: self::words($percent));
        Cache::put('trip_commission', self::words($percent));
        Cache::forget(CACHE_BUSINESS_SETTINGS);
    }

    private static function save(?array $next): void
    {
        updateBusinessSetting(keyName: self::NEXT, settingType: self::NEXT, value: $next ?? []); // the column takes no null
        Cache::forget(CACHE_BUSINESS_SETTINGS);
    }

    private static function tell(callable $words): void
    {
        \App\Lib\AfterAnswer::run(fn() => CityBroadcast::people(DB::table('users')->where('user_type', DRIVER), $words, 'commission'));
    }
}
