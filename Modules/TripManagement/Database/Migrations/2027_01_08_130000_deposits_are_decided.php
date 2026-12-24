<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A paid deposit never goes back, nor to the driver, by itself. When the ride did not take place E-Ride
 * holds it: one case, with what happened. The customer may ask for it in the app, and staff decide:
 * back to the customer, shared with the driver, or kept.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('deposit_cases')) {
            Schema::create('deposit_cases', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->foreignUuid('trip_request_id')->index();
                $t->foreignUuid('deposit_id')->index();
                // A payment that came too late, or twice: its own case, the deposit itself is untouched.
                $t->foreignUuid('payment_request_id')->nullable()->unique();
                $t->foreignUuid('customer_id')->index();
                $t->foreignUuid('driver_id')->nullable()->index();
                $t->decimal('amount', 23, 3);
                $t->string('situation', 30);       // customer_cancelled | driver_cancelled | no_driver | eride_cancelled | no_agreement | late_payment
                $t->string('hint', 30)->nullable(); // what speaks for the customer: driver_late, identity_mismatch...
                $t->json('facts')->nullable();     // times and distances, as they were at that moment
                $t->string('status', 10)->default('open');   // open | decided
                $t->timestamp('asked_at')->nullable();
                $t->string('reason', 40)->nullable();
                $t->string('comment', 500)->nullable();
                $t->string('phone', 20)->nullable();
                $t->decimal('to_customer', 23, 3)->default(0);
                $t->decimal('to_driver', 23, 3)->default(0);
                $t->decimal('to_eride', 23, 3)->default(0);
                $t->string('note', 500)->nullable();        // what the customer is told
                $t->foreignUuid('decided_by')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();
                $t->index(['status', 'asked_at']);
            });
        }
        if (!Schema::hasColumn('trip_deposits', 'driver_km_paid')) {
            Schema::table('trip_deposits', function (Blueprint $t) {
                // How far the driver was from the pickup when the deposit was paid: did they come?
                $t->decimal('driver_km_paid', 8, 3)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_cases');
        Schema::table('trip_deposits', fn(Blueprint $t) => $t->dropColumn('driver_km_paid'));
    }
};
