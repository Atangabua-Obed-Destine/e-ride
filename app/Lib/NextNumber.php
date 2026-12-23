<?php

namespace App\Lib;

use Illuminate\Support\Facades\DB;

/**
 * The next trip or order number. Two bookings at the same moment used to read the same highest
 * number: two trips shared one, and one of two food orders failed. MySQL's own counter
 * (a table that only counts, started above the numbers in use) gives each caller its own,
 * without making anybody wait. A booking that fails leaves a gap.
 */
class NextNumber
{
    public const TRIPS = 'trip_numbers';
    public const STORE_ORDERS = 'store_order_numbers';

    /** $highest: the number in use, for when the counter cannot be used (as before). */
    public static function take(string $counter, callable $highest): int
    {
        try {
            $id = (int)DB::table($counter)->insertGetId(['taken_at' => now()]);
            if ($id % 500 === 0) {
                DB::table($counter)->where('id', '<', $id)->delete();
            }
            return $id;
        } catch (\Throwable) {
            return (int)$highest() + 1;
        }
    }
}
