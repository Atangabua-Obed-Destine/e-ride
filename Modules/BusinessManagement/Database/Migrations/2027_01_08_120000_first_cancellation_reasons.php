<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * With no reason written in the admin, every cancelled trip said "Other" and E-Ride never learnt why.
 * A first list, for each side and moment, to be changed in Business setup; nothing is added where the
 * admin has reasons of their own.
 */
return new class extends Migration {
    private const REASONS = [
        'cancellation_reasons' => [
            'customer' => [
                'accepted_ride' => ['The driver is taking too long', 'The driver asked me to cancel', 'The driver asked for more money', 'The pickup place is wrong', 'I booked by mistake', 'My plans changed'],
                'ongoing_ride' => ['I want to get down here', 'The driver is not taking the right road', 'The vehicle has a problem', 'I do not feel safe'],
            ],
            'driver' => [
                'accepted_ride' => ['The customer is not answering', 'The customer asked me to cancel', 'The pickup is too far', 'The road to the pickup is blocked', 'Too many people or bags', 'My vehicle has a problem'],
                'ongoing_ride' => ['The customer wants to get down here', 'The road is blocked', 'My vehicle has a problem', 'I do not feel safe'],
            ],
        ],
        'parcel_cancellation_reasons' => [
            'customer' => [
                'accepted_ride' => ['The driver is taking too long', 'The driver asked me to cancel', 'The driver asked for more money', 'The address is wrong', 'I am not sending it any more'],
                'ongoing_ride' => ['The receiver cannot take it', 'The address is wrong', 'I need the parcel back'],
            ],
            'driver' => [
                'accepted_ride' => ['The customer is not answering', 'The customer asked me to cancel', 'The pickup is too far', 'The parcel is too big or not allowed', 'My vehicle has a problem'],
                'ongoing_ride' => ['The receiver is not answering', 'The address is wrong', 'The road is blocked', 'My vehicle has a problem'],
            ],
        ],
    ];

    public function up(): void
    {
        foreach (self::REASONS as $table => $sides) {
            foreach ($sides as $side => $moments) {
                foreach ($moments as $moment => $titles) {
                    if (DB::table($table)->where(['user_type' => $side, 'cancellation_type' => $moment])->exists()) {
                        continue;
                    }
                    foreach ($titles as $i => $title) {
                        // One second apart: the list keeps this order.
                        DB::table($table)->insert(['id' => (string)Str::uuid(), 'title' => $title, 'cancellation_type' => $moment, 'user_type' => $side,
                            'is_active' => 1, 'created_at' => now()->addSeconds($i), 'updated_at' => now()]);
                    }
                }
            }
        }
    }

    public function down(): void
    {
        foreach (self::REASONS as $table => $sides) {
            DB::table($table)->whereIn('title', collect($sides)->flatten()->unique()->all())->delete();
        }
    }
};
