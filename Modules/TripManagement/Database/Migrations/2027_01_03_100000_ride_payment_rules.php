<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How rides are paid, per zone (the zone fare page), and what a ride carries:
 *  - pay_timing: 'after' the ride (as before) or 'upfront', the whole price once a driver accepts.
 *  - fare_mode: for rides paid after, 'final' (worked out again at the end, as before) or
 *    'estimate' (the price shown when booking). Upfront always charges the estimate.
 *  - upfront_booking_fee: E-Ride's fee on a ride paid upfront.
 *  - someone_else_status / someone_else_booking_fee: booking a ride for another person
 *    (always paid upfront, at the estimate, with this fee instead of the upfront fee).
 * A ride keeps what applied when it was booked (pay_upfront, fixed_fare, booking_fee), with
 * the number of people riding and, for someone else, the rider's name and phone.
 * An upfront payment is a booking deposit of kind 'full' (the price plus the fee).
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('zone_wise_default_trip_fares', function (Blueprint $t) {
            if (!Schema::hasColumn('zone_wise_default_trip_fares', 'pay_timing')) {
                $t->string('pay_timing', 10)->default('after');
                $t->string('fare_mode', 10)->default('final');
                $t->decimal('upfront_booking_fee', 23, 3)->default(0);
                $t->boolean('someone_else_status')->default(0);
                $t->decimal('someone_else_booking_fee', 23, 3)->default(0);
            }
        });

        Schema::table('trip_requests', function (Blueprint $t) {
            if (!Schema::hasColumn('trip_requests', 'passenger_count')) {
                $t->unsignedTinyInteger('passenger_count')->default(1);
                $t->boolean('for_someone')->default(0);
                $t->string('rider_name', 120)->nullable();
                $t->string('rider_phone', 30)->nullable();
                $t->boolean('pay_upfront')->default(0);
                $t->boolean('fixed_fare')->default(0);
                $t->decimal('booking_fee', 23, 3)->default(0);
            }
        });

        Schema::table('trip_deposits', function (Blueprint $t) {
            if (!Schema::hasColumn('trip_deposits', 'kind')) {
                // deposit: the small booking deposit; full: the whole price paid upfront.
                $t->string('kind', 10)->default('deposit');
                // Part of the amount that is E-Ride's booking fee (never counted toward the fare).
                $t->decimal('booking_fee', 23, 3)->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('zone_wise_default_trip_fares', function (Blueprint $t) {
            $t->dropColumn(['pay_timing', 'fare_mode', 'upfront_booking_fee', 'someone_else_status', 'someone_else_booking_fee']);
        });
        Schema::table('trip_requests', function (Blueprint $t) {
            $t->dropColumn(['passenger_count', 'for_someone', 'rider_name', 'rider_phone', 'pay_upfront', 'fixed_fare', 'booking_fee']);
        });
        Schema::table('trip_deposits', function (Blueprint $t) {
            $t->dropColumn(['kind', 'booking_fee']);
        });
    }
};
