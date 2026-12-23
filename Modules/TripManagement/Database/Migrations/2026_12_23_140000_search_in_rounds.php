<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drivers are asked in rounds, the nearest first (Service\DriverSearch): how far a request has
 * reached so far is on the trip. Requests nobody took are kept (demand_gaps): where drivers are
 * missing. Drivers have a home city, and a permit for cities that ask for papers.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('trip_requests', function (Blueprint $table) {
            if (!Schema::hasColumn('trip_requests', 'search_km')) {
                $table->decimal('search_km', 6, 1)->nullable();          // reached so far
                $table->unsignedTinyInteger('search_round')->default(0);
                $table->unsignedSmallInteger('search_asked')->default(0); // drivers rung
                $table->timestamp('search_next_at')->nullable()->index();
                $table->boolean('route_estimated')->default(false);       // distance guessed, not from a map
            }
        });
        Schema::table('driver_details', function (Blueprint $table) {
            if (!Schema::hasColumn('driver_details', 'home_city_id')) {
                $table->unsignedBigInteger('home_city_id')->nullable()->index();
                $table->unsignedBigInteger('told_city_id')->nullable();   // the city they were last told about
                $table->timestamp('nudged_at')->nullable();               // "riders near you" push
                $table->timestamp('went_silent_at')->nullable();          // set offline because the phone was silent
            }
        });
        if (!Schema::hasTable('driver_city_permits')) {
            Schema::create('driver_city_permits', function (Blueprint $table) {
                $table->id();
                $table->uuid('driver_id');
                $table->unsignedBigInteger('city_id');                    // the main city of an area
                $table->string('status', 10)->default('waiting')->index(); // waiting | approved | refused
                $table->json('papers')->nullable();                       // paper key => [file, number, until]
                $table->string('note', 255)->nullable();
                $table->uuid('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->date('valid_until')->nullable();
                $table->timestamps();
                $table->unique(['driver_id', 'city_id']);
            });
        }
        if (!Schema::hasTable('demand_gaps')) {
            Schema::create('demand_gaps', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 16);                               // no_driver | not_open | between | outside
                $table->string('service', 12)->default('ride');
                $table->unsignedBigInteger('city_id')->nullable()->index();
                $table->unsignedBigInteger('to_city_id')->nullable();
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->uuid('user_id')->nullable();
                $table->uuid('trip_request_id')->nullable();
                $table->unsignedSmallInteger('asked')->default(0);
                $table->timestamp('created_at')->nullable()->index();
                $table->index(['kind', 'created_at']);
            });
        }
        // Today's drivers are at home where they were last seen.
        DB::statement('UPDATE driver_details d JOIN user_last_locations l ON l.user_id = d.user_id SET d.home_city_id = l.city_id WHERE d.home_city_id IS NULL AND l.city_id IS NOT NULL');
    }

    public function down(): void
    {
        Schema::table('trip_requests', fn(Blueprint $t) => $t->dropColumn(['search_km', 'search_round', 'search_asked', 'search_next_at', 'route_estimated']));
        Schema::table('driver_details', fn(Blueprint $t) => $t->dropColumn(['home_city_id', 'told_city_id', 'nudged_at', 'went_silent_at']));
        Schema::dropIfExists('driver_city_permits');
        Schema::dropIfExists('demand_gaps');
    }
};
