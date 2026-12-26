<?php

namespace Modules\TransactionManagement\Service;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\TransactionManagement\Entities\RevenueShareLine;
use Modules\TransactionManagement\Entities\RevenueShareStatement;
use Modules\TransactionManagement\Lib\RevenueShareSettings;
use Modules\UserManagement\Lib\TestAccounts;

/**
 * The technology partner's monthly share of E-Ride's earnings.
 *
 * Each month: start from what E-Ride earned on the platform, VAT excluded; take off earnings
 * reversed by refunds; split each earning at its service's rate. Coupons and discounts E-Ride
 * offers stay E-Ride's cost (the commission is the one actually booked on the discounted fare).
 *
 * Earnings, by the moment E-Ride booked them:
 *  - transport (rides, scheduled rides, parcels, food and shop deliveries, moves, emergency rides):
 *    each trip's commission without VAT (transactions 'admin_commission' minus trip_request_fees.vat_tax);
 *    booking fees, deposit shares kept, move booking fees, late-return fees; a shop's own delivery
 *    share (store_orders.own_delivery_share, when delivered);
 *  - services: Homes & spaces reservation fees;
 *  - food (only when switched on): E-Ride's percentage of food and shop orders (store_orders.commission);
 *  - bus: an agency's monthly booking-charge statement, in the month the agency paid it.
 * Test accounts (training, the closed test) never count: trips, fees and orders of a test customer
 * or driver are left out.
 * A parcel cancelled while returning gives the customer the whole fare back: its commission
 * comes off as a negative line.
 *
 * The statement for a month is issued on the statement day of the next month; E-Ride can flag
 * lines until the flag day, and pays the undisputed amount by the pay day. A flagged line is held
 * back; answered "upheld" it comes off, answered "dismissed" it counts, on the next statement if
 * this one was already paid.
 */
class RevenueShareService
{
    public const TRANSPORT_FEES = ['booking_fee', 'deposit_commission', 'move_booking_fee', 'return_time_exceed_fee'];
    public const SERVICE_FEES = ['listing_reservation_fee'];

    protected ?string $adminId = null;

    public function adminId(): ?string
    {
        return $this->adminId ??= DB::table('users')->where('user_type', ADMIN_USER_TYPES[0])->orderBy('created_at')->value('id');
    }

    /** The lines a month would have now, nothing saved. */
    public function preview(CarbonInterface $month, ?RevenueShareStatement $except = null): Collection
    {
        $s = RevenueShareSettings::all();
        $from = Carbon::parse($month)->startOfMonth();
        $to = $from->copy()->endOfMonth();
        // A month never counts its own statement's lines as taken (a draft being looked at again).
        $except ??= RevenueShareStatement::where('month', $from->toDateString())->first();
        $taken = $this->alreadyCounted($except?->id);

        $lines = collect()
            ->merge($this->tripCommissions($from, $to, $taken, $s))
            ->merge($this->feeRows($from, $to, $taken, $s))
            ->merge($this->ownDeliveries($from, $to, $taken, $s))
            ->merge($this->foodCommissions($from, $to, $except?->id, $s))
            ->merge($this->busStatements($from, $to, $taken, $s))
            ->merge($this->reversals($from, $to, $taken, $s))
            ->merge($this->carried($taken, $except?->id));

        return $lines->sortBy('earned_at')->values();
    }

    /** Builds (or rebuilds) a month's draft statement. Issued and paid statements never change. */
    public function generate(CarbonInterface $month): RevenueShareStatement
    {
        $first = Carbon::parse($month)->startOfMonth()->toDateString();
        return DB::transaction(function () use ($first) {
            $statement = RevenueShareStatement::where('month', $first)->lockForUpdate()->first()
                ?? RevenueShareStatement::create(['month' => $first, 'status' => RevenueShareStatement::DRAFT]);
            if ($statement->status !== RevenueShareStatement::DRAFT) {
                return $statement;
            }
            // Manual adjustments stay; everything else is worked out again.
            $statement->lines()->where('source_type', '!=', 'manual')->delete();
            $now = now();
            foreach ($this->preview(Carbon::parse($first), $statement)->chunk(500) as $chunk) {
                RevenueShareLine::insert($chunk->map(fn($l) => $l + [
                    'id' => (string)Str::uuid(),
                    'statement_id' => $statement->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }
            $statement->rates = RevenueShareSettings::all() + ['pilot_ends' => RevenueShareSettings::pilotEnds()?->toDateString()];
            $statement->save();
            return $this->recalculate($statement);
        });
    }

    /** Issues a month's statement: the lines are fixed, E-Ride may flag them, payment falls due. */
    public function issue(RevenueShareStatement $statement): RevenueShareStatement
    {
        if ($statement->status !== RevenueShareStatement::DRAFT) {
            return $statement;
        }
        $statement = $this->generate($statement->month);
        $s = RevenueShareSettings::all();
        $next = $statement->month->copy()->addMonthNoOverflow()->startOfMonth();
        DB::transaction(function () use ($statement, $s, $next) {
            $statement->forceFill([
                'status' => RevenueShareStatement::ISSUED,
                'issued_at' => now(),
                'flag_until' => $next->copy()->day($s['flag_day'])->toDateString(),
                'due_on' => $next->copy()->day($s['pay_day'])->toDateString(),
            ])->save();
            // Lines carried from earlier statements are now paid here, not again later.
            $carried = $statement->lines()->where('source_type', 'line')->pluck('source_id');
            if ($carried->isNotEmpty()) {
                RevenueShareLine::whereIn('id', $carried)->update(['carried_to' => $statement->id]);
            }
        });
        return $statement->fresh();
    }

    public function recalculate(RevenueShareStatement $statement): RevenueShareStatement
    {
        $lines = $statement->lines()->get();
        $counted = $lines->filter(fn($l) => $l->flag !== RevenueShareLine::FLAG_UPHELD);
        $base = round($counted->sum('base'), 2);
        $partner = round($counted->sum('partner_amount'), 2);
        $statement->forceFill([
            'base_total' => $base,
            'partner_total' => $partner,
            'eride_total' => round($base - $partner, 2),
            'held_total' => round($lines->where('flag', RevenueShareLine::FLAG_OPEN)->sum('partner_amount'), 2),
            'payable' => round($lines->filter(fn($l) => $l->payable())->sum('partner_amount'), 2),
            'lines_count' => $lines->count(),
        ])->save();
        return $statement;
    }

    /** E-Ride questions a line before the flag day. It is held back until answered. */
    public function flag(RevenueShareLine $line, string $note, ?string $userId): RevenueShareLine
    {
        $statement = $line->statement;
        if (!$statement->flagWindowOpen()) {
            throw ValidationException::withMessages(['line' => translate('Lines can only be flagged on an issued statement, until the flag day.')]);
        }
        if ($line->flag !== null) {
            throw ValidationException::withMessages(['line' => translate('This line is already flagged.')]);
        }
        $line->forceFill(['flag' => RevenueShareLine::FLAG_OPEN, 'flag_note' => $note, 'flagged_by' => $userId, 'flagged_at' => now()])->save();
        $this->recalculate($statement);
        return $line;
    }

    /** The answer to a flag, after checking it together (against Fapshi's records). */
    public function answer(RevenueShareLine $line, bool $upheld, ?string $note, ?string $userId): RevenueShareLine
    {
        if ($line->flag !== RevenueShareLine::FLAG_OPEN) {
            throw ValidationException::withMessages(['line' => translate('This line has no open flag.')]);
        }
        $line->forceFill([
            'flag' => $upheld ? RevenueShareLine::FLAG_UPHELD : RevenueShareLine::FLAG_DISMISSED,
            'answer' => $note, 'answered_by' => $userId, 'answered_at' => now(),
        ])->save();
        $this->recalculate($line->statement);
        return $line;
    }

    /** An agreed correction or cost (a negative amount lowers E-Ride's earning before the split). */
    public function addAdjustment(RevenueShareStatement $statement, string $service, float $base, string $note, ?string $userId): RevenueShareLine
    {
        if ($statement->status === RevenueShareStatement::PAID) {
            throw ValidationException::withMessages(['amount' => translate('This statement is paid. Add it to the next one.')]);
        }
        if (!in_array($service, ['transport', 'services', 'food', 'bus'], true)) {
            throw ValidationException::withMessages(['service' => translate('Choose a service.')]);
        }
        $pct = RevenueShareSettings::percentFor($service, $statement->month->copy()->endOfMonth());
        $line = RevenueShareLine::create(array_merge($this->line(
            earnedAt: $statement->month->copy()->endOfMonth(), service: $service, kind: 'adjustment', sourceType: 'manual',
            sourceId: null, reference: Str::limit($note, 115, ''), paymentRef: null, method: null, base: $base, pct: $pct,
        ), ['statement_id' => $statement->id, 'note' => $note]));
        $this->recalculate($statement);
        return $line;
    }

    public function removeAdjustment(RevenueShareLine $line): void
    {
        if ($line->source_type !== 'manual' || $line->statement->status === RevenueShareStatement::PAID) {
            throw ValidationException::withMessages(['line' => translate('Only an adjustment on an unpaid statement can be removed.')]);
        }
        $statement = $line->statement;
        $line->delete();
        $this->recalculate($statement);
    }

    public function markPaid(RevenueShareStatement $statement, float $amount, string $reference, ?string $paidOn, ?string $userId): RevenueShareStatement
    {
        if ($statement->status !== RevenueShareStatement::ISSUED) {
            throw ValidationException::withMessages(['reference' => translate('Only an issued statement can be marked paid.')]);
        }
        $statement->forceFill([
            'status' => RevenueShareStatement::PAID,
            'paid_at' => $paidOn ? Carbon::parse($paidOn)->setTimeFrom(now()) : now(),
            'paid_amount' => round($amount, 2),
            'paid_reference' => $reference,
            'paid_by' => $userId,
        ])->save();
        return $statement;
    }

    /**
     * Issues last month's statement once its statement day comes (the scheduler, daily).
     * Returns the statement issued, if any.
     */
    public function tick(?CarbonInterface $now = null): ?RevenueShareStatement
    {
        $now = $now ? Carbon::parse($now) : now();
        $s = RevenueShareSettings::all();
        if (!$s['status'] || $now->day < $s['statement_day']) {
            return null;
        }
        $month = $now->copy()->startOfMonth()->subMonthNoOverflow();
        $existing = RevenueShareStatement::where('month', $month->toDateString())->first();
        if ($existing && $existing->status !== RevenueShareStatement::DRAFT) {
            return null;
        }
        return $this->issue($existing ?? $this->generate($month));
    }

    // ---------------------------------------------------------------------------------------
    // Earnings
    // ---------------------------------------------------------------------------------------

    /** source_type|source_id pairs already on another statement, so nothing is counted twice. */
    protected function alreadyCounted(?string $exceptStatementId): array
    {
        return RevenueShareLine::query()
            ->when($exceptStatementId, fn($q) => $q->where('statement_id', '!=', $exceptStatementId))
            ->whereIn('source_type', ['trip', 'transaction', 'store_order', 'bus_statement', 'trip_refund', 'line'])
            ->get(['source_type', 'source_id'])
            ->mapWithKeys(fn($l) => [$l->source_type . '|' . $l->source_id => true])
            ->all();
    }

    protected function tripCommissions(Carbon $from, Carbon $to, array $taken, array $s): array
    {
        $admin = $this->adminId();
        if (!$admin) {
            return [];
        }
        $rows = DB::table('transactions as t')
            ->join('trip_requests as r', 'r.id', '=', 't.attribute_id')
            ->join('trip_request_fees as f', 'f.trip_request_id', '=', 'r.id')
            ->where('t.user_id', $admin)
            ->where('t.attribute', 'admin_commission')
            ->where('t.credit', '>', 0)
            ->whereBetween('t.created_at', [$from, $to])
            ->tap(fn($q) => $this->withoutTestTrips($q))
            ->groupBy('r.id', 'r.ref_id', 'r.type', 'r.ride_request_type', 'r.is_move', 'r.is_health_ride', 'r.payment_method', 'f.admin_commission', 'f.vat_tax')
            ->get([
                'r.id', 'r.ref_id', 'r.type', 'r.ride_request_type', 'r.is_move', 'r.is_health_ride', 'r.payment_method',
                'f.admin_commission', 'f.vat_tax', DB::raw('MIN(t.created_at) as earned_at'),
            ]);
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('id')->all();
        $storeTrips = DB::table('store_orders')->whereIn('trip_request_id', $ids)->pluck('trip_request_id')->flip();
        $refs = $this->fapshiRefs($ids);
        $lines = [];
        foreach ($rows as $r) {
            if (isset($taken['trip|' . $r->id])) {
                continue;
            }
            $kind = match (true) {
                isset($storeTrips[$r->id]) => 'delivery',
                (bool)$r->is_move => 'move',
                (bool)$r->is_health_ride => 'emergency_ride',
                $r->type === 'parcel' => 'parcel',
                $r->ride_request_type === 'scheduled' => 'scheduled_ride',
                default => 'ride',
            };
            $at = Carbon::parse($r->earned_at);
            $lines[] = $this->line(
                earnedAt: $at, service: 'transport', kind: $kind, sourceType: 'trip', sourceId: $r->id,
                reference: $r->ref_id, paymentRef: $refs[$r->id] ?? null, method: isset($refs[$r->id]) ? 'fapshi' : $r->payment_method,
                base: round((float)$r->admin_commission - (float)$r->vat_tax, 2), pct: RevenueShareSettings::transportPercent($at, $s),
            );
        }
        return $lines;
    }

    protected function feeRows(Carbon $from, Carbon $to, array $taken, array $s): array
    {
        $admin = $this->adminId();
        if (!$admin) {
            return [];
        }
        $rows = DB::table('transactions as t')
            ->leftJoin('trip_requests as r', 'r.id', '=', 't.attribute_id')
            ->leftJoin('listing_reservations as lr', 'lr.id', '=', 't.attribute_id')
            ->where('t.user_id', $admin)
            ->whereIn('t.attribute', array_merge(self::TRANSPORT_FEES, self::SERVICE_FEES))
            ->tap(fn($q) => $this->withoutTestTrips($q, nullable: true))
            ->when(TestAccounts::ids(), fn($q, $test) => $q
                ->where(fn($w) => $w->whereNull('lr.seeker_id')->orWhereNotIn('lr.seeker_id', $test))
                ->where(fn($w) => $w->whereNull('lr.owner_id')->orWhereNotIn('lr.owner_id', $test)))
            ->where('t.credit', '>', 0)
            ->whereBetween('t.created_at', [$from, $to])
            ->get(['t.id', 't.attribute', 't.attribute_id', 't.credit', 't.created_at', 'r.ref_id', 'r.payment_method']);
        $refs = $this->fapshiRefs($rows->pluck('attribute_id')->filter()->unique()->all());
        $lines = [];
        foreach ($rows as $r) {
            if (isset($taken['transaction|' . $r->id])) {
                continue;
            }
            $service = in_array($r->attribute, self::SERVICE_FEES, true) ? 'services' : 'transport';
            $at = Carbon::parse($r->created_at);
            $lines[] = $this->line(
                earnedAt: $at, service: $service, kind: $r->attribute, sourceType: 'transaction', sourceId: $r->id,
                reference: $r->ref_id ?? Str::limit((string)$r->attribute_id, 8, ''), paymentRef: $refs[$r->attribute_id] ?? null,
                method: isset($refs[$r->attribute_id]) ? 'fapshi' : $r->payment_method,
                base: round((float)$r->credit, 2), pct: RevenueShareSettings::percentFor($service, $at, $s),
            );
        }
        return $lines;
    }

    /** A shop delivering with its own staff: E-Ride's part of the delivery fee. */
    protected function ownDeliveries(Carbon $from, Carbon $to, array $taken, array $s): array
    {
        if (!Schema::hasTable('store_orders')) {
            return [];
        }
        $rows = DB::table('store_orders')
            ->where('own_delivery_share', '>', 0)
            ->whereBetween('delivered_at', [$from, $to])
            ->when(TestAccounts::ids(), fn($q, $test) => $q->whereNotIn('customer_id', $test))
            ->get(['id', 'ref_id', 'own_delivery_share', 'delivered_at', 'payment_method']);
        $lines = [];
        foreach ($rows as $r) {
            if (isset($taken['store_order|' . $r->id])) {
                continue;
            }
            $at = Carbon::parse($r->delivered_at);
            $lines[] = $this->line(
                earnedAt: $at, service: 'transport', kind: 'own_delivery', sourceType: 'store_order', sourceId: $r->id,
                reference: $r->ref_id, paymentRef: null, method: $r->payment_method,
                base: round((float)$r->own_delivery_share, 2), pct: RevenueShareSettings::transportPercent($at, $s),
            );
        }
        return $lines;
    }

    /**
     * E-Ride's percentage of the orders delivered in the month. A refund given after an order was
     * counted lowers that percentage: the difference comes off (even once the switch is off).
     */
    protected function foodCommissions(Carbon $from, Carbon $to, ?string $exceptStatementId, array $s): array
    {
        if (!Schema::hasColumn('store_orders', 'commission')) {
            return [];
        }
        $counted = RevenueShareLine::where('source_type', 'store_commission')
            ->when($exceptStatementId, fn($q) => $q->where('statement_id', '!=', $exceptStatementId))
            ->groupBy('source_id')->selectRaw('source_id, SUM(base) AS base, MAX(share_percent) AS pct')->get()->keyBy('source_id');
        $columns = ['id', 'ref_id', 'commission', 'delivered_at', 'payment_method'];
        $rows = !$s['food_counts'] ? collect() : DB::table('store_orders')->where('status', 'delivered')->where('commission', '>', 0)
            ->whereBetween('delivered_at', [$from, $to])
            ->when(TestAccounts::ids(), fn($q, $test) => $q->whereNotIn('customer_id', $test))->get($columns);
        foreach ($counted->keys()->chunk(500) as $ids) {
            $rows = $rows->merge(DB::table('store_orders')->whereIn('id', $ids)->get($columns));
        }
        $lines = [];
        foreach ($rows->unique('id') as $r) {
            $before = $counted[$r->id] ?? null;
            $base = round((float)$r->commission - (float)($before->base ?? 0), 2);
            if ($base == 0.0) {
                continue;
            }
            $lines[] = $this->line(
                earnedAt: $before ? $to : Carbon::parse($r->delivered_at), service: 'food', kind: $before ? 'food_refund' : 'food_commission',
                sourceType: 'store_commission', sourceId: $r->id, reference: $r->ref_id, paymentRef: null, method: $r->payment_method,
                base: $base, pct: $before ? (float)$before->pct : $s['food_percent'],
            );
        }
        return $lines;
    }

    /** An agency's booking charges for a month, counted when the agency pays them. */
    protected function busStatements(Carbon $from, Carbon $to, array $taken, array $s): array
    {
        if (!Schema::hasTable('bus_statements')) {
            return [];
        }
        $rows = DB::table('bus_statements as b')
            ->leftJoin('bus_agencies as a', 'a.id', '=', 'b.agency_id')
            ->where('b.status', 'paid')
            ->where('b.total', '>', 0)
            ->whereBetween('b.paid_at', [$from, $to])
            ->get(['b.id', 'b.month', 'b.total', 'b.paid_at', 'b.reference', 'a.name']);
        $lines = [];
        foreach ($rows as $r) {
            if (isset($taken['bus_statement|' . $r->id])) {
                continue;
            }
            $at = Carbon::parse($r->paid_at);
            $lines[] = $this->line(
                earnedAt: $at, service: 'bus', kind: 'bus_charge', sourceType: 'bus_statement', sourceId: $r->id,
                reference: trim(($r->name ?? '') . ' · ' . Carbon::parse($r->month)->format('M Y'), ' ·'), paymentRef: $r->reference, method: 'agency',
                base: round((float)$r->total, 2), pct: $s['bus_percent'],
            );
        }
        return $lines;
    }

    /** A parcel cancelled while returning: the whole fare went back, so its commission comes off. */
    protected function reversals(Carbon $from, Carbon $to, array $taken, array $s): array
    {
        $rows = DB::table('transactions as t')
            ->join('trip_requests as r', 'r.id', '=', 't.attribute_id')
            ->join('trip_request_fees as f', 'f.trip_request_id', '=', 'r.id')
            ->where('t.attribute', 'parcel_cancel_payment_reverse')
            ->where('t.credit', '>', 0)
            ->whereBetween('t.created_at', [$from, $to])
            ->tap(fn($q) => $this->withoutTestTrips($q))
            ->groupBy('r.id', 'r.ref_id', 'f.admin_commission', 'f.vat_tax')
            ->get(['r.id', 'r.ref_id', 'f.admin_commission', 'f.vat_tax', DB::raw('MIN(t.created_at) as at')]);
        $lines = [];
        foreach ($rows as $r) {
            $base = round((float)$r->admin_commission - (float)$r->vat_tax, 2);
            if (isset($taken['trip_refund|' . $r->id]) || $base <= 0) {
                continue;
            }
            $at = Carbon::parse($r->at);
            $lines[] = $this->line(
                earnedAt: $at, service: 'transport', kind: 'refund', sourceType: 'trip_refund', sourceId: $r->id,
                reference: $r->ref_id, paymentRef: null, method: null,
                base: -$base, pct: RevenueShareSettings::transportPercent($at, $s),
            );
        }
        return $lines;
    }

    /** Flagged lines found right after their statement was paid: they are paid now. */
    protected function carried(array $taken, ?string $exceptStatementId): array
    {
        $rows = RevenueShareLine::query()
            ->where('flag', RevenueShareLine::FLAG_DISMISSED)
            ->whereNull('carried_to')
            ->whereHas('statement', fn($q) => $q->where('status', RevenueShareStatement::PAID))
            ->when($exceptStatementId, fn($q) => $q->where('statement_id', '!=', $exceptStatementId))
            ->with('statement')
            ->get();
        $lines = [];
        foreach ($rows as $l) {
            if (isset($taken['line|' . $l->id])) {
                continue;
            }
            $lines[] = [
                'earned_at' => $l->earned_at, 'service' => $l->service, 'kind' => 'carried', 'source_type' => 'line', 'source_id' => $l->id,
                'reference' => Str::limit(trim(($l->reference ?? '') . ' · ' . $l->statement->month->format('M Y'), ' ·'), 115, ''),
                'payment_ref' => $l->payment_ref, 'method' => $l->method, 'base' => $l->base, 'share_percent' => $l->share_percent,
                'partner_amount' => $l->partner_amount, 'eride_amount' => $l->eride_amount,
                'flag' => null, 'flag_note' => null, 'flagged_by' => null, 'flagged_at' => null, 'answer' => null, 'answered_by' => null,
                'answered_at' => null, 'carried_to' => null, 'note' => null,
            ];
        }
        return $lines;
    }

    /** Leaves out trips of test accounts (training, the closed test): customer or driver. */
    protected function withoutTestTrips($query, bool $nullable = false): void
    {
        $test = TestAccounts::ids();
        if (!$test) {
            return;
        }
        $query->where(fn($w) => ($nullable ? $w->whereNull('r.customer_id')->orWhereNotIn('r.customer_id', $test) : $w->whereNotIn('r.customer_id', $test)))
            ->where(fn($w) => $w->whereNull('r.driver_id')->orWhereNotIn('r.driver_id', $test));
    }

    /** Fapshi transaction ids for trips: the trip's own payment, else its deposit or upfront payment. */
    protected function fapshiRefs(array $tripIds): array
    {
        if (empty($tripIds)) {
            return [];
        }
        $refs = [];
        foreach (array_chunk($tripIds, 500) as $ids) {
            $deposits = DB::table('trip_deposits')->whereIn('trip_request_id', $ids)->pluck('trip_request_id', 'id');
            DB::table('payment_requests')
                ->where('is_paid', 1)->whereNotNull('transaction_id')
                ->where(fn($q) => $q->where(fn($q) => $q->where('attribute', 'order')->whereIn('attribute_id', $ids))
                    ->orWhere(fn($q) => $q->where('attribute', 'trip_deposit')->whereIn('attribute_id', $deposits->keys()->all())))
                ->orderBy('updated_at')
                ->get(['attribute', 'attribute_id', 'transaction_id'])
                ->each(function ($p) use (&$refs, $deposits) {
                    $trip = $p->attribute === 'order' ? $p->attribute_id : ($deposits[$p->attribute_id] ?? null);
                    // The trip's own payment wins over its deposit.
                    if ($trip && (!isset($refs[$trip]) || $p->attribute === 'order')) {
                        $refs[$trip] = $p->transaction_id;
                    }
                });
        }
        return $refs;
    }

    protected function line(CarbonInterface $earnedAt, string $service, string $kind, string $sourceType, ?string $sourceId, ?string $reference,
                            ?string $paymentRef, ?string $method, float $base, float $pct): array
    {
        $partner = round($base * $pct / 100, 2);
        return [
            'earned_at' => Carbon::parse($earnedAt)->toDateTimeString(), 'service' => $service, 'kind' => $kind,
            'source_type' => $sourceType, 'source_id' => $sourceId,
            'reference' => $reference !== null ? Str::limit($reference, 115, '') : null,
            'payment_ref' => $paymentRef !== null ? Str::limit($paymentRef, 115, '') : null,
            'method' => $method !== null ? Str::limit($method, 28, '') : null,
            'base' => $base, 'share_percent' => $pct, 'partner_amount' => $partner, 'eride_amount' => round($base - $partner, 2),
            'flag' => null, 'flag_note' => null, 'flagged_by' => null, 'flagged_at' => null, 'answer' => null, 'answered_by' => null,
            'answered_at' => null, 'carried_to' => null, 'note' => null,
        ];
    }

    /** Totals by service, for the statement and the preview. */
    public static function byService(Collection $lines): array
    {
        $out = [];
        foreach (['transport', 'services', 'food', 'bus'] as $service) {
            $l = $lines->filter(fn($x) => (is_array($x) ? $x['service'] : $x->service) === $service
                && (is_array($x) ? true : $x->flag !== RevenueShareLine::FLAG_UPHELD));
            $base = round($l->sum(fn($x) => is_array($x) ? $x['base'] : $x->base), 2);
            $partner = round($l->sum(fn($x) => is_array($x) ? $x['partner_amount'] : $x->partner_amount), 2);
            $out[$service] = ['count' => $l->count(), 'base' => $base, 'partner' => $partner, 'eride' => round($base - $partner, 2)];
        }
        return $out;
    }
}
