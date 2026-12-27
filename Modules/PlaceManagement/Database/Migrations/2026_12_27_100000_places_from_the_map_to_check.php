<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Places brought from OpenStreetMap for Explore wait for somebody at E-Ride to look at them:
 * check_state is "waiting" or "refused" (null: an ordinary listing). map_ref is what OpenStreetMap
 * calls it, so the same place is never brought twice, not even after it was refused or removed.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('places', function (Blueprint $t) {
            if (!Schema::hasColumn('places', 'check_state')) {
                $t->string('check_state', 10)->nullable()->index();
            }
            if (!Schema::hasColumn('places', 'map_ref')) {
                $t->string('map_ref', 24)->nullable()->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('places', function (Blueprint $t) {
            $t->dropIndex(['check_state']);
            $t->dropIndex(['map_ref']);
            $t->dropColumn(['check_state', 'map_ref']);
        });
    }
};
