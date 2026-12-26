<?php

namespace Modules\TransactionManagement\Lib;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * The revenue share agreed with the technology partner (Money > Revenue share), with defaults.
 *
 * Rides, scheduled rides, parcels and deliveries: the pilot rate for the first months after the
 * commercial launch (and before it), then the rate set in the agreement. Other services and bus
 * agencies each have their own rate. Every rate is the partner's % of E-Ride's earning, VAT excluded.
 */
class RevenueShareSettings
{
    public const TYPE = 'revenue_share_settings';

    public static function all(): array
    {
        $get = fn(string $key, $default) => businessConfig($key, self::TYPE)?->value ?? $default;
        $pct = fn(string $key, float $default) => min(100, max(0, (float)$get($key, $default)));
        $launch = $get('revenue_share_launch_date', null);
        return [
            // Off until the agreement is signed: no statement is issued on the 1st.
            'status' => (string)$get('revenue_share_status', '0') === '1',
            'partner_name' => (string)$get('revenue_share_partner_name', 'I-NNOVA'),
            'launch_date' => filled($launch) ? (string)$launch : null,
            'pilot_months' => min(36, max(0, (int)$get('revenue_share_pilot_months', 12))),
            'transport_pilot_percent' => $pct('revenue_share_transport_pilot_percent', 10),
            'transport_percent' => $pct('revenue_share_transport_percent', 15),
            'services_percent' => $pct('revenue_share_services_percent', 30),
            'bus_percent' => $pct('revenue_share_bus_percent', 60),
            // E-Ride's percentage of food and shop orders: counted only once agreed.
            'food_counts' => (string)$get('revenue_share_food_counts', '0') === '1',
            'food_percent' => $pct('revenue_share_food_percent', 30),
            // The statement for a month is issued on this day of the next month, flags close on
            // the flag day, and the undisputed amount is due on the pay day.
            'statement_day' => min(28, max(1, (int)$get('revenue_share_statement_day', 1))),
            'flag_day' => min(28, max(1, (int)$get('revenue_share_flag_day', 7))),
            'pay_day' => min(28, max(1, (int)$get('revenue_share_pay_day', 10))),
        ];
    }

    public static function enabled(): bool
    {
        return self::all()['status'];
    }

    /** The day the pilot ends (null while there is no launch date: everything is pilot). */
    public static function pilotEnds(?array $s = null): ?Carbon
    {
        $s ??= self::all();
        return $s['launch_date'] ? Carbon::parse($s['launch_date'])->startOfDay()->addMonthsNoOverflow($s['pilot_months']) : null;
    }

    /** The partner's % of a transport earning made at this moment. */
    public static function transportPercent(CarbonInterface $at, ?array $s = null): float
    {
        $s ??= self::all();
        $ends = self::pilotEnds($s);
        return ($ends === null || $at->lt($ends)) ? $s['transport_pilot_percent'] : $s['transport_percent'];
    }

    public static function percentFor(string $service, CarbonInterface $at, ?array $s = null): float
    {
        $s ??= self::all();
        return match ($service) {
            'transport' => self::transportPercent($at, $s),
            'services' => $s['services_percent'],
            'bus' => $s['bus_percent'],
            'food' => $s['food_percent'],
            default => 0.0,
        };
    }

    public static function save(array $data): void
    {
        $map = [
            'status' => 'revenue_share_status', 'partner_name' => 'revenue_share_partner_name',
            'launch_date' => 'revenue_share_launch_date', 'pilot_months' => 'revenue_share_pilot_months',
            'transport_pilot_percent' => 'revenue_share_transport_pilot_percent', 'transport_percent' => 'revenue_share_transport_percent',
            'services_percent' => 'revenue_share_services_percent', 'bus_percent' => 'revenue_share_bus_percent',
            'food_counts' => 'revenue_share_food_counts', 'food_percent' => 'revenue_share_food_percent',
            'statement_day' => 'revenue_share_statement_day', 'flag_day' => 'revenue_share_flag_day', 'pay_day' => 'revenue_share_pay_day',
        ];
        foreach ($map as $field => $key) {
            if (array_key_exists($field, $data)) {
                // The column takes no null: an empty launch date is stored as '' (read back as none).
                updateBusinessSetting(keyName: $key, settingType: self::TYPE, value: (string)($data[$field] ?? ''));
            }
        }
        \Illuminate\Support\Facades\Cache::forget(CACHE_BUSINESS_SETTINGS);
        if (class_exists(\App\Lib\BusinessSettingCache::class)) {
            \App\Lib\BusinessSettingCache::flush();
        }
    }
}
