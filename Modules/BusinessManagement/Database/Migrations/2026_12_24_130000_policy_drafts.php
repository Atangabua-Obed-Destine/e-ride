<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The next text of a policy page, seen only by the team until it is published. Kept away from
 * business_settings, which the apps' configuration reads.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('policy_drafts')) {
            Schema::create('policy_drafts', function (Blueprint $table) {
                $table->string('page', 40)->primary();
                $table->longText('value');
                $table->uuid('saved_by')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_drafts');
    }
};
