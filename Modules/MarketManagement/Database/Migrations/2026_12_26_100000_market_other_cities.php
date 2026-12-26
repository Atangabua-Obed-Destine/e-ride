<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Market between cities: which other cities a shop sends to, how (bus agency, courier, its own
 * car), the price and the days; which items can travel; and on an order, what was sent, when it
 * should arrive, and whether it did.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('market_shop_sends')) {
            Schema::create('market_shop_sends', function (Blueprint $t) {
                $t->id();
                $t->foreignUuid('shop_id')->index();
                // Null: every other city.
                $t->unsignedBigInteger('city_id')->nullable()->index();
                $t->string('way', 10)->default('bus');
                // The bus agency or courier, when the shop always uses the same.
                $t->string('agency', 80)->nullable();
                $t->decimal('price', 12, 2)->default(0);
                // The buyer pays the sending to the agency when collecting the parcel, not to the shop.
                $t->boolean('collect')->default(false);
                $t->unsignedTinyInteger('days')->default(2);
                $t->timestamps();
            });
        }
        Schema::table('market_shops', function (Blueprint $t) {
            if (!Schema::hasColumn('market_shops', 'sends_far')) {
                $t->boolean('sends_far')->default(false);
                // before | arrival | both: when a buyer in another city pays the shop.
                $t->string('far_pay', 10)->default('both');
            }
        });
        Schema::table('market_items', function (Blueprint $t) {
            if (!Schema::hasColumn('market_items', 'far')) {
                $t->boolean('far')->default(true);
            }
        });
        Schema::table('market_orders', function (Blueprint $t) {
            if (!Schema::hasColumn('market_orders', 'send_city_id')) {
                $t->unsignedBigInteger('send_city_id')->nullable();
                $t->string('send_way', 10)->nullable();
                $t->string('send_agency', 80)->nullable();
                $t->decimal('send_fee', 12, 2)->nullable();
                $t->boolean('send_collect')->default(false);
                $t->unsignedTinyInteger('send_days')->nullable();
                $t->string('parcel_ref', 60)->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->timestamp('arrive_by')->nullable()->index();
                $t->timestamp('arrival_asked_at')->nullable();
                $t->timestamp('missing_at')->nullable();
                $t->string('missing_note', 300)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_shop_sends');
        Schema::table('market_shops', fn(Blueprint $t) => $t->dropColumn(['sends_far', 'far_pay']));
        Schema::table('market_items', fn(Blueprint $t) => $t->dropColumn('far'));
        Schema::table('market_orders', fn(Blueprint $t) => $t->dropColumn(['send_city_id', 'send_way', 'send_agency', 'send_fee', 'send_collect',
            'send_days', 'parcel_ref', 'sent_at', 'arrive_by', 'arrival_asked_at', 'missing_at', 'missing_note']));
    }
};
