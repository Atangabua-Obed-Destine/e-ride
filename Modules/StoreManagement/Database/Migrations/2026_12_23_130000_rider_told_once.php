<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Your rider is on the way" once per rider, remembered on the order. It was remembered in the
 * cache, which every deploy empties: one forgotten order told its customer 19,000 times.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('store_orders', 'rider_told_id')) {
            Schema::table('store_orders', function (Blueprint $table) {
                $table->uuid('rider_told_id')->nullable();
                $table->timestamp('stuck_told_at')->nullable();   // staff told once that nobody moves
            });
            // Orders under way: their customer already knows.
            DB::statement("UPDATE store_orders o JOIN trip_requests t ON t.id = o.trip_request_id SET o.rider_told_id = t.driver_id WHERE t.driver_id IS NOT NULL");
        }
    }

    public function down(): void
    {
        Schema::table('store_orders', fn(Blueprint $table) => $table->dropColumn(['rider_told_id', 'stuck_told_at']));
    }
};
