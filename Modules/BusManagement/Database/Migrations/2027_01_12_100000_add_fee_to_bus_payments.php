<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The part of a ticket's Mobile Money payment that the passenger paid on top to cover Fapshi's fee. */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('bus_payments', 'fee')) {
            Schema::table('bus_payments', fn(Blueprint $t) => $t->unsignedInteger('fee')->default(0)->after('amount'));
        }
    }

    public function down(): void
    {
        Schema::table('bus_payments', fn(Blueprint $t) => $t->dropColumn('fee'));
    }
};
