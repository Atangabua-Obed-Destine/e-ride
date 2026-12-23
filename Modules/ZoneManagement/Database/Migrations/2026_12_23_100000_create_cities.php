<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cities (Modules\ZoneManagement\Lib\Cities): where E-Ride is, where it will be, and what is on
 * in each. A zone stays the ride area drawn on the map; a city may have none yet. Towns served
 * together (Limbe, Tiko and Mutengene with Buea) are parts of one city: parent_id.
 */
return new class extends Migration {
    /** Tables whose rows belong to a city, filled by InCity and cities:retag. */
    private const TABLES = ['users', 'user_last_locations', 'stores', 'places', 'landmarks', 'listings', 'market_shops',
        'market_venues', 'job_posts', 'job_alerts', 'bus_agencies', 'bus_destinations', 'tours'];

    public function up(): void
    {
        if (!Schema::hasTable('cities')) {
            Schema::create('cities', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('parent_id')->nullable()->index();   // served with this city
                $table->string('name', 80)->unique();
                $table->string('name_fr', 80)->nullable();
                $table->string('slug', 90)->unique();
                $table->json('aliases')->nullable();                            // other spellings people type
                $table->string('region', 20)->nullable()->index();              // CameroonRegions
                $table->decimal('latitude', 10, 7);
                $table->decimal('longitude', 10, 7);
                $table->decimal('reach_km', 5, 1)->default(10);                 // how far from the centre is still this city
                $table->uuid('zone_id')->nullable()->index();                   // the ride area, once drawn
                $table->string('status', 12)->default('listed')->index();       // listed | preparing | soon | open | paused
                $table->timestamp('opened_at')->nullable();
                $table->json('services')->nullable();                           // service => true/false; absent = as everywhere
                $table->json('settings')->nullable();                           // CitySettings
                $table->json('driver_papers')->nullable();                      // papers this city asks of drivers
                $table->json('checklist')->nullable();                          // what head office ticked before opening
                $table->decimal('route_factor', 4, 2)->nullable();              // road km for 1 km in a straight line
                $table->decimal('speed_kmh', 5, 1)->nullable();                 // door to door
                $table->timestamp('learned_at')->nullable();
                $table->unsignedSmallInteger('sort')->default(0);
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('city_waitlist')) {
            Schema::create('city_waitlist', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('city_id')->index();
                $table->uuid('user_id');
                $table->string('role', 10)->default('customer');
                $table->timestamp('told_at')->nullable();                       // the "we are open" push
                $table->timestamps();
                $table->unique(['city_id', 'user_id']);
            });
        }
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && !Schema::hasColumn($name, 'city_id')) {
                Schema::table($name, fn(Blueprint $table) => $table->unsignedBigInteger('city_id')->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name) && Schema::hasColumn($name, 'city_id')) {
                Schema::table($name, fn(Blueprint $table) => $table->dropColumn('city_id'));
            }
        }
        Schema::dropIfExists('city_waitlist');
        Schema::dropIfExists('cities');
    }
};
