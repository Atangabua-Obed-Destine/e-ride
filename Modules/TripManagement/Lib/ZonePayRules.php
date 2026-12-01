<?php

namespace Modules\TripManagement\Lib;

use Modules\FareManagement\Entities\ZoneWiseDefaultTripFare;
use Modules\VehicleManagement\Entities\VehicleCategory;

/**
 * How rides are paid in a zone (the zone fare page), and what a new ride gets from it.
 *  - pay_timing: 'after' the ride, or 'upfront' (the whole price once a driver accepts).
 *  - fare_mode: for rides paid after, 'final' (worked out again at the end) or 'estimate'
 *    (the price shown when booking). Upfront always charges the estimate.
 *  - upfront_booking_fee: E-Ride's fee on a ride paid upfront (never the driver's).
 *  - someone_else / someone_else_booking_fee: booking for another person, always paid
 *    upfront at the estimate, with this fee instead of the upfront fee.
 * Moves keep their own way (the deposit is the booking fee, the price agreed in person).
 */
class ZonePayRules
{
    public const AFTER = 'after';
    public const UPFRONT = 'upfront';
    public const FINAL = 'final';
    public const ESTIMATE = 'estimate';

    /** @var array<string, array> per request */
    protected static array $cache = [];

    public static function forZone(?string $zoneId): array
    {
        if (!$zoneId) {
            return self::defaults();
        }
        return self::$cache[$zoneId] ??= (function () use ($zoneId) {
            $row = ZoneWiseDefaultTripFare::where('zone_id', $zoneId)->first();
            if (!$row) {
                return self::defaults();
            }
            $timing = $row->pay_timing === self::UPFRONT ? self::UPFRONT : self::AFTER;
            return [
                'pay_timing' => $timing,
                // Upfront always charges the estimate.
                'fare_mode' => $timing === self::UPFRONT ? self::ESTIMATE : ($row->fare_mode === self::ESTIMATE ? self::ESTIMATE : self::FINAL),
                'upfront_booking_fee' => round(max(0, (float)$row->upfront_booking_fee), 2),
                'someone_else' => (bool)$row->someone_else_status,
                'someone_else_booking_fee' => round(max(0, (float)$row->someone_else_booking_fee), 2),
            ];
        })();
    }

    public static function defaults(): array
    {
        return ['pay_timing' => self::AFTER, 'fare_mode' => self::FINAL, 'upfront_booking_fee' => 0.0,
            'someone_else' => false, 'someone_else_booking_fee' => 0.0];
    }

    /**
     * What a new ride in this zone carries: [pay_upfront, fixed_fare, booking_fee].
     * A ride for someone else is always upfront, at the estimate, with the someone-else fee.
     */
    public static function forBooking(?string $zoneId, bool $forSomeone): array
    {
        $rules = self::forZone($zoneId);
        if ($forSomeone) {
            return ['pay_upfront' => true, 'fixed_fare' => true, 'booking_fee' => $rules['someone_else_booking_fee']];
        }
        $upfront = $rules['pay_timing'] === self::UPFRONT;
        return [
            'pay_upfront' => $upfront,
            'fixed_fare' => $rules['fare_mode'] === self::ESTIMATE,
            'booking_fee' => $upfront ? $rules['upfront_booking_fee'] : 0.0,
        ];
    }

    /** How many people a vehicle category carries: its seats, else 1 on a motorbike and 4 in anything else. */
    public static function maxPassengers(VehicleCategory|string|null $category): int
    {
        if (is_string($category)) {
            $category = VehicleCategory::find($category);
        }
        if (!$category) {
            return 4;
        }
        if ((int)$category->seats > 0) {
            return min(60, (int)$category->seats);
        }
        return $category->type === 'motor_bike' ? 1 : 4;
    }

    public static function forget(): void
    {
        self::$cache = [];
    }
}
