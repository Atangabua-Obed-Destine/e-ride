<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The technology partner's share of E-Ride's earnings (RevenueShareService):
 * one statement per month, one line per earning (a trip's commission, a booking
 * fee, an agency's paid bus statement...), each with the partner's % and amount.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('revenue_share_statements')) {
            Schema::create('revenue_share_statements', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->date('month')->unique();              // the 1st of the month the earnings belong to
                $t->string('status', 20)->default('draft'); // draft | issued | paid
                $t->json('rates')->nullable();              // the rates and launch date used
                $t->decimal('base_total', 24, 2)->default(0);
                $t->decimal('partner_total', 24, 2)->default(0);
                $t->decimal('eride_total', 24, 2)->default(0);
                $t->decimal('held_total', 24, 2)->default(0);  // partner amount on flagged lines, not payable yet
                $t->decimal('payable', 24, 2)->default(0);
                $t->unsignedInteger('lines_count')->default(0);
                $t->timestamp('issued_at')->nullable();
                $t->date('flag_until')->nullable();
                $t->date('due_on')->nullable();
                $t->timestamp('paid_at')->nullable();
                $t->decimal('paid_amount', 24, 2)->nullable();
                $t->string('paid_reference', 120)->nullable();
                $t->string('paid_by', 36)->nullable();
                $t->timestamps();
            });
        }

        if (!Schema::hasTable('revenue_share_lines')) {
            Schema::create('revenue_share_lines', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('statement_id')->index();
                $t->timestamp('earned_at')->nullable();
                $t->string('service', 20);       // transport | services | bus | adjustment
                $t->string('kind', 40);          // ride, parcel, delivery, booking_fee, bus_charge, refund, carried, adjustment...
                $t->string('source_type', 40);   // trip | transaction | store_order | bus_statement | line | manual
                $t->string('source_id', 64)->nullable();
                $t->string('reference', 120)->nullable();   // what people recognise: trip number, agency and month
                $t->string('payment_ref', 120)->nullable(); // Fapshi transaction id, or the agency's payment reference
                $t->string('method', 30)->nullable();       // fapshi | cash | wallet | ...
                $t->decimal('base', 24, 2)->default(0);     // E-Ride's earning, VAT excluded (negative for a reversal)
                $t->decimal('share_percent', 6, 2)->default(0);
                $t->decimal('partner_amount', 24, 2)->default(0);
                $t->decimal('eride_amount', 24, 2)->default(0);
                $t->string('flag', 20)->nullable();         // null | open | upheld (line removed) | dismissed (line stands)
                $t->text('flag_note')->nullable();
                $t->string('flagged_by', 36)->nullable();
                $t->timestamp('flagged_at')->nullable();
                $t->text('answer')->nullable();
                $t->string('answered_by', 36)->nullable();
                $t->timestamp('answered_at')->nullable();
                $t->uuid('carried_to')->nullable();          // a line dismissed after payment is paid on this later statement
                $t->text('note')->nullable();
                $t->timestamps();
                $t->index(['source_type', 'source_id', 'kind']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('revenue_share_lines');
        Schema::dropIfExists('revenue_share_statements');
    }
};
