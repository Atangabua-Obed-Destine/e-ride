<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Counters for trip and order numbers (App\Lib\NextNumber), started above the numbers in use. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['trip_numbers' => ['trip_requests', 99999], 'store_order_numbers' => ['store_orders', 1000]] as $counter => [$table, $from]) {
            if (Schema::hasTable($counter)) {
                continue;
            }
            Schema::create($counter, function (Blueprint $t) {
                $t->id();
                $t->timestamp('taken_at')->nullable();
            });
            $next = max($from, (int)(Schema::hasTable($table) ? DB::table($table)->max('ref_id') : 0)) + 1;
            DB::statement("ALTER TABLE `$counter` AUTO_INCREMENT = $next");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_numbers');
        Schema::dropIfExists('store_order_numbers');
    }
};
