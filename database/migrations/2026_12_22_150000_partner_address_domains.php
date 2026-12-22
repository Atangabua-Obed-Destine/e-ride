<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A partner's own domain (App\Lib\CustomDomains): for now E-Ride Verified Market shops, as a paid
 * extra. Asked when, paid until when (or given free by the admin), when its DNS last pointed here.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('partner_addresses', function (Blueprint $table) {
            if (!Schema::hasColumn('partner_addresses', 'domain_requested_at')) {
                $table->timestamp('domain_requested_at')->nullable()->after('custom_domain');
                $table->timestamp('domain_paid_until')->nullable()->after('domain_requested_at');
                $table->boolean('domain_free')->default(false)->after('domain_paid_until');
                $table->timestamp('domain_dns_ok_at')->nullable()->after('domain_free');
                $table->timestamp('domain_checked_at')->nullable()->after('domain_dns_ok_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('partner_addresses', function (Blueprint $table) {
            $table->dropColumn(['domain_requested_at', 'domain_paid_until', 'domain_free', 'domain_dns_ok_at', 'domain_checked_at']);
        });
    }
};
