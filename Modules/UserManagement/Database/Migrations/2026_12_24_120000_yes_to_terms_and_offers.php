<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What each person said yes or no to: the terms (which version, when, where) and offers and news.
 * One row per answer, never changed: it is the proof. users.offers_ok is the last answer about
 * offers, null when never asked.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('user_consents')) {
            Schema::create('user_consents', function (Blueprint $table) {
                $table->id();
                $table->uuid('user_id');
                $table->string('kind', 10); // terms, offers
                $table->boolean('given');
                $table->string('version', 30)->nullable(); // of the terms that were shown
                $table->string('source', 20); // app, driver_app, bus_web, shop_web, admin
                $table->timestamp('created_at')->useCurrent();
                $table->index(['user_id', 'kind', 'id']);
            });
        }
        if (!Schema::hasColumn('users', 'offers_ok')) {
            Schema::table('users', fn(Blueprint $table) => $table->boolean('offers_ok')->nullable());
        }
        if (!Schema::hasColumn('send_notifications', 'kind')) {
            // offer: only people who said yes to offers; service: everyone.
            Schema::table('send_notifications', fn(Blueprint $table) => $table->string('kind', 10)->default('offer'));
        }
    }

    public function down(): void
    {
        Schema::table('send_notifications', fn(Blueprint $table) => $table->dropColumn('kind'));
        Schema::table('users', fn(Blueprint $table) => $table->dropColumn('offers_ok'));
        Schema::dropIfExists('user_consents');
    }
};
