<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The booking deposit is the least a ride costs, and it stays on the booking when the driver cancels.
 * What must go back to a customer who got no ride is sent by Mobile Money: one row each, with the
 * number, until somebody at E-Ride has sent it (the wallet is only used where the admin offers it).
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('money_backs')) {
            Schema::create('money_backs', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('trip_request_id')->index();
                $t->foreignUuid('deposit_id')->nullable()->index();
                $t->foreignUuid('customer_id')->index();
                // A payment that came too late, sent back once.
                $t->foreignUuid('payment_request_id')->nullable()->unique();
                $t->decimal('amount', 23, 3);
                $t->string('phone', 20)->nullable();
                $t->string('name', 120)->nullable();
                $t->string('why', 160)->nullable();
                $t->string('status', 10)->default('pending');   // pending | sent
                $t->string('reference', 60)->nullable();
                $t->foreignUuid('sent_by')->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->timestamps();
                $t->index(['status', 'created_at']);
            });
        }
        Schema::table('trip_deposits', function (Blueprint $t) {
            if (!Schema::hasColumn('trip_deposits', 'minimum_added')) {
                // Added to the fare to reach the deposit, the least a ride costs.
                $t->decimal('minimum_added', 23, 3)->default(0);
                // Where a refund went: wallet | momo.
                $t->string('refunded_to', 10)->nullable();
            }
        });
        Schema::table('trip_requests', function (Blueprint $t) {
            if (!Schema::hasColumn('trip_requests', 'rebooked_to')) {
                // The driver cancelled and E-Ride offered the ride again: the trip that goes on.
                $t->foreignUuid('rebooked_to')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('trip_requests', fn(Blueprint $t) => $t->dropColumn('rebooked_to'));
        Schema::dropIfExists('money_backs');
        Schema::table('trip_deposits', fn(Blueprint $t) => $t->dropColumn(['minimum_added', 'refunded_to']));
    }
};
