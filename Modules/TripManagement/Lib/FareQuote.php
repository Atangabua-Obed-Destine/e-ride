<?php

namespace Modules\TripManagement\Lib;

use Illuminate\Support\Facades\Cache;

/**
 * The price a customer books at is the price E-Ride worked out, never the one the phone sends.
 * Every estimate is kept for an hour (a few per customer); the booking for the same thing (same
 * ends, stops, vehicle or parcel, same time) takes its numbers from there.
 */
class FareQuote
{
    private const MINUTES = 60;
    private const KEEP = 8;
    /** About 50 m: the same point, even rounded by the phone. */
    private const NEAR = 0.0005;

    /** What a booking takes from the quote. */
    private const FIELDS = ['estimated_fare', 'extra_estimated_fare', 'extra_discount_fare', 'extra_discount_amount', 'return_fee',
        'cancellation_fee', 'extra_return_fee', 'extra_cancellation_fee', 'extra_fare_amount', 'extra_fare_fee', 'surge_multiplier'];

    /** Keeps what the estimate answered. $estimates: one per vehicle, or the parcel's own. */
    public static function keep(string $userId, $request, iterable $estimates, bool $guessed = false): void
    {
        $estimates = collect($estimates);
        $rows = $request->type === PARCEL ? ['parcel' => $estimates->all()] : $estimates->mapWithKeys(fn($e) => [(string)(((array)$e)['vehicle_category_id'] ?? '') => (array)$e])->all();
        $fares = [];
        foreach ($rows as $key => $row) {
            $fares[$key] = collect(self::FIELDS)->mapWithKeys(fn($f) => [$f => (float)($row[$f] ?? 0)])->all() + [
                'distance' => (float)($row['estimated_distance'] ?? 0),
                'minutes' => (float)($row['estimated_duration'] ?? 0),
                // The distance was guessed (no map answered): cities:learn leaves such trips out.
                'guessed' => $guessed,
            ];
        }
        $all = self::all($userId);
        array_unshift($all, self::what($request) + ['at' => time(), 'fares' => $fares]);
        Cache::put(self::key($userId), array_slice($all, 0, self::KEEP), now()->addMinutes(self::MINUTES));
    }

    /** The numbers for this booking, or null when nothing like it was priced in the last hour. */
    public static function find(string $userId, $request): ?array
    {
        $want = self::what($request);
        foreach (self::all($userId) as $quote) {
            if ($quote['at'] < time() - self::MINUTES * 60 || !self::same($quote, $want)) {
                continue;
            }
            $fare = $quote['fares'][$want['type'] === PARCEL ? 'parcel' : (string)$request->input('vehicle_category_id')] ?? null;
            if ($fare) {
                return $fare;
            }
        }
        return null;
    }

    private static function all(string $userId): array
    {
        return (array)Cache::get(self::key($userId), []);
    }

    private static function key(string $userId): string
    {
        return 'fare_quotes:' . $userId;
    }

    private static function what($request): array
    {
        $point = fn($raw) => array_map('floatval', array_slice(array_values((array)(is_array($raw) ? $raw : json_decode((string)$raw, true))), 0, 2));
        $stops = $request->input('intermediate_coordinates');
        $stops = is_array($stops) ? $stops : json_decode((string)$stops, true);
        $scheduled = $request->input('ride_request_type') === SCHEDULED && $request->filled('scheduled_at');
        return [
            'type' => $request->input('type'),
            'from' => $point($request->input('pickup_coordinates')),
            'to' => $point($request->input('destination_coordinates')),
            'stops' => collect(is_array($stops) ? $stops : [])->map($point)->all(),
            'scheduled' => $scheduled ? (int)strtotime((string)$request->input('scheduled_at')) : null,
            'emergency' => filter_var($request->input('health_ride'), FILTER_VALIDATE_BOOLEAN),
            'parcel' => $request->input('type') === PARCEL
                ? [(string)$request->input('parcel_category_id'), (float)($request->input('parcel_weight') ?? $request->input('weight'))] : null,
        ];
    }

    private static function same(array $a, array $b): bool
    {
        if ($a['type'] !== $b['type'] || $a['emergency'] !== $b['emergency'] || $a['parcel'] != $b['parcel'] || count($a['stops']) !== count($b['stops'])) {
            return false;
        }
        if (($a['scheduled'] === null) !== ($b['scheduled'] === null) || abs((int)$a['scheduled'] - (int)$b['scheduled']) > 60) {
            return false;
        }
        $pairs = [[$a['from'], $b['from']], [$a['to'], $b['to']]];
        foreach ($a['stops'] as $i => $stop) {
            $pairs[] = [$stop, $b['stops'][$i]];
        }
        foreach ($pairs as [$x, $y]) {
            if (count($x) < 2 || count($y) < 2 || abs($x[0] - $y[0]) > self::NEAR || abs($x[1] - $y[1]) > self::NEAR) {
                return false;
            }
        }
        return true;
    }
}
