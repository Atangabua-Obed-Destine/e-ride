<?php

use App\Lib\PartnerAddresses;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each partner's own address: {slug}.{base}, e.g. vatican-express.eride.innovakickstarter.com
 * (App\Lib\PartnerAddresses). One list for every kind of partner, so a name is never used twice.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('partner_addresses')) {
            Schema::create('partner_addresses', function (Blueprint $table) {
                $table->id();
                $table->string('kind', 10);              // store (the brand) | bus (an agency) | company (bus head office) | hotel
                $table->uuid('owner_id');
                $table->string('slug', 63)->unique();    // one DNS label
                $table->string('custom_domain', 190)->nullable()->unique(); // later: the partner's own domain
                $table->timestamps();
                $table->unique(['kind', 'owner_id']);
            });
        }
        // Every partner already on E-Ride gets its address now; new ones get theirs when first needed.
        PartnerAddresses::ensureAll();
    }

    public function down(): void
    {
        Schema::dropIfExists('partner_addresses');
    }
};
