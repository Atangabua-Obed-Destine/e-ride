<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The driver's own car as the customer sees it once the driver accepts: its colour and
// up to 4 photos (uploaded on the admin vehicle page for now).
return new class extends Migration {
    public function up(): void
    {
        Schema::table('vehicles', function (Blueprint $t) {
            if (!Schema::hasColumn('vehicles', 'color')) {
                $t->string('color', 40)->nullable();
                $t->json('photos')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('vehicles', function (Blueprint $t) {
            $t->dropColumn(['color', 'photos']);
        });
    }
};
