<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff limited to some cities (no row: all of them). */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('employee_cities')) {
            Schema::create('employee_cities', function (Blueprint $table) {
                $table->id();
                $table->uuid('user_id');
                $table->unsignedBigInteger('city_id')->index();
                $table->timestamps();
                $table->unique(['user_id', 'city_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_cities');
    }
};
