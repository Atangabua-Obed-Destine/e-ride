<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "I'm on it": who of the team took a line of the activity button, and until when it counts. */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('staff_activity_claims')) {
            return;
        }
        Schema::create('staff_activity_claims', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 80);
            $table->string('item', 120);
            $table->uuid('user_id');
            $table->string('name', 80);
            $table->dateTime('until');
            $table->timestamps();
            $table->unique(['scope', 'item']);
            $table->index('until');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_activity_claims');
    }
};
