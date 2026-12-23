<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Landmarks and places brought in from OpenStreetMap say so: its contributors are credited where they show. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['landmarks', 'places'] as $name) {
            if (!Schema::hasColumn($name, 'source')) {
                Schema::table($name, fn(Blueprint $table) => $table->string('source', 20)->nullable()->index());
            }
        }
    }

    public function down(): void
    {
        foreach (['landmarks', 'places'] as $name) {
            Schema::table($name, fn(Blueprint $table) => $table->dropColumn('source'));
        }
    }
};
