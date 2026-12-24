<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drivers are told before E-Ride's commission changes, and a trip that was already accepted keeps
 * the old one: the percentage promised for this trip, and to which driver.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('trip_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('trip_requests', 'commission_percent')) {
                $table->decimal('commission_percent', 5, 2)->nullable();
            }
            if (!Schema::hasColumn('trip_requests', 'commission_driver_id')) {
                $table->uuid('commission_driver_id')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('trip_requests', fn(Blueprint $table) => $table->dropColumn(['commission_percent', 'commission_driver_id']));
    }
};
