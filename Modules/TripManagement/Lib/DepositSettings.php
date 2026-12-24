<?php

namespace Modules\TripManagement\Lib;

use Modules\TripManagement\Entities\TripRequest;

/**
 * Booking deposit settings (Trip management > Booking deposit), with defaults.
 * The amount itself is per zone and vehicle category, in the fare setup.
 * Moves have their own values (MoveSettings); forTrip() picks the right ones.
 */
class DepositSettings
{
    public static function all(): array
    {
        $get = fn(string $key, $default) => businessConfig($key, TRIP_SETTINGS)?->value ?? $default;
        $commission = (float)(get_cache('trip_commission') ?? 0);
        return [
            'status' => (string)$get('booking_deposit_status', '0') === '1',
            // Minutes the customer has to pay after a driver accepts.
            'window_minutes' => max(1, (int)$get('booking_deposit_window_minutes', 3)),
            // Scheduled rides: when the deposit is asked for. 'accept' (default): when a driver accepts,
            // with a countdown like a ride for now; not paid, no booking. 'booking': when the ride is booked,
            // before any driver sees it. 'before_pickup': once a driver has accepted, this many minutes before the pickup.
            'scheduled_timing' => in_array($get('booking_deposit_scheduled_timing', 'accept'), ['accept', 'booking', 'before_pickup'], true)
                ? $get('booking_deposit_scheduled_timing', 'accept') : 'accept',
            'scheduled_before_minutes' => min(1440, max(10, (int)$get('booking_deposit_scheduled_before_minutes', 60))),
            // Minutes to pay a scheduled ride's deposit once a driver accepts (or when asked before the pickup).
            'scheduled_window_minutes' => max(1, (int)$get('booking_deposit_scheduled_window_minutes', 30)),
            // A scheduled ride cancelled earlier than this many minutes before the pickup is "in good time" for staff.
            'scheduled_free_cancel_minutes' => min(2880, max(0, (int)$get('booking_deposit_scheduled_free_cancel_minutes', 60))),
            // Reminders to rider and driver this many minutes before a scheduled ride (0: none), and again at its time.
            'scheduled_reminder_minutes' => min(1440, max(0, (int)$get('booking_deposit_scheduled_reminder_minutes', 60))),
            // A scheduled ride no driver accepted is cancelled (its deposit held) this many minutes after its pickup time.
            'scheduled_no_driver_minutes' => min(240, max(0, (int)$get('booking_deposit_scheduled_no_driver_minutes', 15))),
            // Cancelled this soon after paying: staff are told, when they decide about the deposit.
            'free_cancel_seconds' => max(0, (int)$get('booking_deposit_free_cancel_seconds', 60)),
            // A driver this many minutes past the promised arrival is late: staff are told, when they decide.
            'late_minutes' => max(1, (int)$get('booking_deposit_late_minutes', 10)),
            // How many days the customer can ask for the deposit of a ride that did not take place.
            'ask_days' => min(90, max(1, (int)$get('booking_deposit_ask_days', 7))),
            // E-Ride's share when a deposit is given to the driver; the driver gets the rest.
            'admin_share_percent' => min(100, max(0, (float)$get('booking_deposit_admin_share_percent', $commission))),
        ];
    }

    /** The same keys, with the E-Ride Move values. */
    public static function move(): array
    {
        $move = MoveSettings::all();
        return array_merge(self::all(), [
            'status' => $move['status'] && $move['deposit_status'],
            'window_minutes' => $move['deposit_window_minutes'],
            'scheduled_window_minutes' => $move['deposit_window_minutes'],
            'free_cancel_seconds' => $move['deposit_free_cancel_seconds'],
            'admin_share_percent' => 100 - $move['deposit_driver_share_percent'],
        ]);
    }

    /** The settings that apply to this trip (a model or an id). */
    public static function forTrip(TripRequest|string|null $trip): array
    {
        $isMove = $trip instanceof TripRequest
            ? (bool)$trip->is_move
            : ($trip && (bool)TripRequest::whereKey($trip)->value('is_move'));
        return $isMove ? self::move() : self::all();
    }

    /** The least a ride in this vehicle costs here: its deposit (0: none, or rides are paid upfront). */
    public static function least(string $zoneId, ?string $vehicleCategoryId): float
    {
        return self::enabled() && ZonePayRules::forZone($zoneId)['pay_timing'] !== ZonePayRules::UPFRONT
            ? app(\Modules\TripManagement\Service\TripDepositService::class)->amountForCategory($zoneId, $vehicleCategoryId) : 0.0;
    }

    /**
     * Fares as the customer sees them before booking: never below the deposit asked for that
     * vehicle, the least a ride costs. Not for moves, nor rides paid upfront or with no deposit.
     */
    public static function floor(iterable $estimates): \Illuminate\Support\Collection
    {
        $on = self::enabled();
        return collect($estimates)->map(function ($entry) use ($on) {
            $entry = (array)$entry;
            $least = $on && empty($entry['is_move']) && empty($entry['pay_upfront']) ? (float)($entry['booking_deposit'] ?? 0) : 0.0;
            $entry['minimum_fare'] = $least;
            $entry['is_minimum'] = false;
            foreach ($least > 0 ? ['estimated_fare', 'discount_fare', 'extra_estimated_fare', 'extra_discount_fare'] : [] as $key) {
                $fare = (float)($entry[$key] ?? 0);
                // 0 on the "extra" ones means there is no extra fare.
                if ($fare < $least && ($fare > 0 || !str_starts_with($key, 'extra_'))) {
                    $entry[$key] = $least;
                    $entry['is_minimum'] = true;
                }
            }
            return $entry;
        });
    }

    public static function enabled(): bool
    {
        return self::all()['status'];
    }
}
