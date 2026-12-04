<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test accounts (training, the closed test): their trips and fees stay out of the earning
 * reports and the revenue share statement. Set by an admin on the customer or driver page.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'is_test_account')) {
            Schema::table('users', function (Blueprint $t) {
                $t->boolean('is_test_account')->default(false)->after('is_active')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'is_test_account')) {
            Schema::table('users', fn(Blueprint $t) => $t->dropColumn('is_test_account'));
        }
    }
};
