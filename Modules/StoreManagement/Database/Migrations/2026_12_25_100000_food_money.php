<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Food & Shops money (E-Ride, 2026-12-25): refunds are required, partners hold their customers'
 * money in their own Fapshi, and E-Ride follows every franc: what is with the partner, what goes to
 * the driver, what is E-Ride's.
 *
 *  - store_refunds + store_refund_events: a customer asks, the partner answers, E-Ride decides,
 *    the money is sent with its reference, the customer confirms. Every step is kept.
 *  - store_adjustments: what a weekly statement must add or take off outside its orders.
 *  - store_orders: when the money of an order was final (settled_at) and who got what.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('stores', function (Blueprint $table) {
            if (!Schema::hasColumn('stores', 'commission_pct')) {
                $table->decimal('commission_pct', 5, 2)->nullable();       // E-Ride's part of the items; null = the general setting
                $table->decimal('owed_limit', 12, 2)->nullable();          // the most it may owe; null = the general setting, 0 = none
                $table->boolean('own_payments_exempt')->default(false);    // may use E-Ride's Fapshi when an own one is required
                $table->timestamp('limit_reached_at')->nullable();         // owes more than its limit
                $table->timestamp('refund_late_at')->nullable();           // did not send a refund in time
            }
        });
        Schema::table('store_orders', function (Blueprint $table) {
            if (!Schema::hasColumn('store_orders', 'settled_at')) {
                $table->timestamp('settled_at')->nullable()->index();      // the money of the order is final (delivered, or decided)
                $table->decimal('pay_fee', 12, 2)->default(0);             // Mobile Money fee the customer paid on top, to a shop's own Fapshi
                $table->decimal('commission_pct', 5, 2)->default(0);       // E-Ride's part of the items, as it was when ordered
                $table->decimal('commission', 12, 2)->default(0);
                $table->decimal('eride_received', 12, 2)->default(0);      // a shop-paid order's delivery fee that E-Ride itself received
                $table->decimal('driver_part', 12, 2)->default(0);
                $table->decimal('eride_part', 12, 2)->default(0);
            }
        });
        Schema::table('store_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('store_payments', 'fee')) {
                $table->unsignedInteger('fee')->default(0);                // inside amount
                $table->timestamp('checked_at')->nullable()->index();      // read again at the partner's Fapshi
                $table->string('check_result', 12)->nullable();            // ok | mismatch | missing | unreachable
                $table->string('check_note', 200)->nullable();
            }
        });
        if (!Schema::hasColumn('store_statements', 'seq')) {
            Schema::table('store_statements', function (Blueprint $table) {
                $table->unsignedSmallInteger('seq')->default(1);           // a second one for the same week (late orders, paid early)
                $table->boolean('early')->default(false);                  // the partner asked for it before Monday
                $table->decimal('commission', 24, 2)->default(0);
                $table->decimal('credits', 24, 2)->default(0);             // taken off (minus: added)
            });
            Schema::table('store_statements', function (Blueprint $table) {
                $table->unique(['store_id', 'period_from', 'seq'], 'store_statements_week_unique');
                $table->dropUnique('store_statements_store_id_period_from_unique');
            });
        }
        if (!Schema::hasTable('store_adjustments')) {
            Schema::create('store_adjustments', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('store_id')->index();                         // the brand
                $table->uuid('store_order_id')->nullable()->index();
                $table->uuid('store_refund_id')->nullable()->index();
                $table->decimal('amount', 12, 2);                          // plus: E-Ride owes the partner; minus: the partner owes more
                $table->string('reason', 30);
                $table->string('note', 300)->nullable();
                $table->string('settled_in', 12)->nullable()->index();     // null: waiting | statement | balance
                $table->uuid('statement_id')->nullable()->index();
                $table->uuid('created_by')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('store_refunds')) {
            Schema::create('store_refunds', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->uuid('store_order_id')->index();
                $table->uuid('store_id')->index();                         // the kitchen
                $table->uuid('brand_id')->index();
                $table->uuid('customer_id')->index();
                $table->uuid('driver_id')->nullable()->index();
                $table->uuid('store_payment_id')->nullable();              // a payment that came too late
                $table->string('payment_reference', 80)->nullable()->unique(); // the same for E-Ride's Fapshi: once each
                $table->string('source', 20);
                $table->string('status', 12)->index();
                $table->string('reason', 30)->nullable();
                $table->string('comment', 600)->nullable();
                $table->json('photos')->nullable();
                $table->json('asked_items')->nullable();                   // null: the whole order
                $table->decimal('asked_amount', 12, 2)->default(0);
                $table->decimal('amount', 12, 2)->default(0);              // agreed
                $table->string('phone', 25)->nullable();
                $table->string('phone_name', 120)->nullable();
                $table->timestamp('answer_by')->nullable();
                $table->string('store_answer', 10)->nullable();            // agreed | refused | none
                $table->string('store_words', 600)->nullable();
                $table->decimal('store_offer', 12, 2)->nullable();
                $table->timestamp('store_answered_at')->nullable();
                $table->uuid('store_answered_by')->nullable();
                $table->string('bearer', 8)->nullable();                   // store | rider | eride
                $table->decimal('store_credit', 12, 2)->default(0);
                $table->decimal('driver_charge', 12, 2)->default(0);
                $table->string('note', 600)->nullable();                   // E-Ride's words to the customer
                $table->uuid('decided_by')->nullable();
                $table->timestamp('decided_at')->nullable();
                $table->string('sender', 8)->nullable();                   // store | eride
                $table->timestamp('send_by')->nullable();
                $table->timestamp('late_told_at')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->string('sent_ref', 80)->nullable();
                $table->uuid('sent_by')->nullable();
                $table->timestamp('received_at')->nullable();              // the customer has the money
                $table->timestamp('not_received_at')->nullable();
                $table->string('not_received_words', 300)->nullable();
                $table->timestamp('closed_at')->nullable();
                $table->timestamps();
            });
        }
        if (!Schema::hasTable('store_refund_events')) {
            Schema::create('store_refund_events', function (Blueprint $table) {
                $table->id();
                $table->uuid('store_refund_id')->index();
                $table->string('who', 10);                                 // customer | store | eride | system
                $table->uuid('user_id')->nullable();
                $table->string('event', 20);
                $table->decimal('amount', 12, 2)->nullable();
                $table->string('words', 600)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
        $this->fill();
    }

    /** Orders delivered before: their money was final then, and who got what. */
    private function fill(): void
    {
        DB::table('store_orders')->where('status', 'delivered')->whereNull('settled_at')->orderBy('id')->chunkById(200, function ($orders) {
            $paid = DB::table('transactions')->where('attribute', 'driver_earning')->where('account', 'receivable_balance')
                ->whereIn('attribute_id', $orders->pluck('trip_request_id')->filter()->all())->groupBy('attribute_id')
                ->selectRaw('attribute_id, SUM(credit) AS s')->pluck('s', 'attribute_id');
            foreach ($orders as $o) {
                $driver = round((float)($paid[$o->trip_request_id] ?? 0), 2);
                $byStore = $o->fulfilment === 'delivery' && $o->delivered_by === 'store';
                $fare = $byStore ? 0 : ((float)$o->store_covers > 0 ? (float)$o->rider_fee : (float)$o->delivery_fee);
                DB::table('store_orders')->where('id', $o->id)->update(['settled_at' => $o->delivered_at ?? $o->updated_at, 'driver_part' => $driver,
                    'eride_part' => round($fare - $driver + (float)$o->own_delivery_share, 2), 'updated_at' => $o->updated_at]);
            }
        });
        // What partners had to send back so far, as refunds.
        foreach (DB::table('store_orders')->where('shop_refund_due', '>', 0)->get() as $o) {
            if (DB::table('store_refunds')->where('store_order_id', $o->id)->exists()) {
                continue;
            }
            $late = (float)$o->refunded_amount <= 0;
            DB::table('store_refunds')->insert(['id' => (string)Str::uuid(), 'store_order_id' => $o->id, 'store_id' => $o->store_id,
                'brand_id' => DB::table('stores')->where('id', $o->store_id)->value('parent_id') ?: $o->store_id, 'customer_id' => $o->customer_id,
                'source' => $late ? 'late_payment' : 'store_cancelled', 'status' => $o->shop_refund_sent_at ? 'done' : 'to_send',
                'asked_amount' => $o->shop_refund_due, 'amount' => $o->shop_refund_due, 'phone' => $o->receiver_phone, 'phone_name' => $o->receiver_name,
                'bearer' => 'store', 'sender' => 'store', 'send_by' => now()->addDays(2), 'sent_at' => $o->shop_refund_sent_at, 'sent_ref' => $o->shop_refund_ref,
                'closed_at' => $o->shop_refund_sent_at, 'created_at' => $o->cancelled_at ?? $o->updated_at, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('store_refund_events');
        Schema::dropIfExists('store_refunds');
        Schema::dropIfExists('store_adjustments');
    }
};
