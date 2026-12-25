<?php

namespace Modules\StoreManagement\Service;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Gateways\Entities\PaymentRequest;
use Modules\Gateways\Library\Payer;
use Modules\Gateways\Library\Payment as PaymentInfo;
use Modules\Gateways\Library\Receiver;
use Modules\Gateways\Traits\Payment;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreAdjustment;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StorePayout;
use Modules\StoreManagement\Entities\StoreStatement;
use Modules\StoreManagement\Lib\StoreMoney;
use Modules\StoreManagement\Lib\StoreSettings;
use Modules\UserManagement\Entities\User;

/**
 * Weekly statements of businesses paid into their own Fapshi: what each owes E-Ride for the orders
 * settled Monday to Sunday (E-Ride's riders' delivery fees, its percentage, resellers, own-delivery share,
 * store covers), less what E-Ride owes it (StoreAdjustment). Made every Monday morning, or before when the
 * business wants to pay early; due after statement_due_days, paid by Mobile Money into E-Ride's account,
 * taken from what E-Ride holds for it, or marked paid by an admin. Late by statement_pause_days, or owing
 * more than its limit: held (StoreMoney::heldFor) until paid.
 */
class StoreStatementService
{
    use Payment;

    public const HOOK = 'storeStatementPaid';
    public const ATTRIBUTE = 'store_statement';

    /** Makes the statements of every finished week not made yet. Returns how many. */
    public function generate(?CarbonInterface $now = null): int
    {
        $weekStart = Carbon::instance($now ?? now())->startOfWeek();
        $brandIds = StoreOrder::where('paid_to', StoreOrder::PAID_TO_SHOP)->whereNull('statement_id')
            ->whereNotNull('settled_at')->where('settled_at', '<', $weekStart)
            ->join('stores', 'stores.id', '=', 'store_orders.store_id')
            ->selectRaw('COALESCE(stores.parent_id, stores.id) AS brand_id')->distinct()->pluck('brand_id');
        // Without orders, but with more to pay than to receive (a refund E-Ride sent for it).
        $owing = StoreAdjustment::whereNull('settled_in')->where('created_at', '<', $weekStart)->groupBy('store_id')->havingRaw('SUM(amount) < 0')->pluck('store_id');
        $made = 0;
        foreach ($brandIds->merge($owing)->unique() as $brandId) {
            $brand = Store::withTrashed()->find($brandId);
            if ($brand) {
                $made += count($this->buildFor($brand, $weekStart));
            }
        }
        return $made;
    }

    /**
     * What a business owes up to now, before Monday: it pays early (to come back under its limit).
     * @throws ValidationException when it owes nothing more
     */
    public function early(Store $brand): StoreStatement
    {
        $made = array_filter($this->buildFor($brand, now()->addSecond(), true), fn(StoreStatement $s) => $s->status === StoreStatement::DUE);
        return end($made) ?: throw ValidationException::withMessages(['statement' => translate('You owe nothing more right now.')]);
    }

    /**
     * One statement per week with orders, for one business. A statement never changes once made: orders
     * settled later for the same week go on another one.
     * @return StoreStatement[]
     */
    protected function buildFor(Store $brand, Carbon $before, bool $early = false): array
    {
        $lock = 'eride:store-statement:' . $brand->id;
        $got = DB::selectOne('SELECT GET_LOCK(?, 10) AS l', [$lock]);
        if ((int)($got->l ?? 0) !== 1) {
            return [];
        }
        try {
            $weeks = StoreMoney::unbilled($brand)->where('settled_at', '<', $before)->orderBy('settled_at')->get()
                ->groupBy(fn(StoreOrder $o) => $o->settled_at->copy()->startOfWeek()->toDateString());
            $adjustments = fn() => StoreAdjustment::where('store_id', $brand->id)->whereNull('settled_in')
                ->where(fn($q) => $q->where('created_at', '<', $before)->orWhere('reason', 'carried'));
            if ($weeks->isEmpty() && (float)$adjustments()->sum('amount') < 0) {
                $weeks = collect([$before->copy()->subSecond()->startOfWeek()->toDateString() => collect()]);
            }
            $made = [];
            foreach ($weeks as $from => $orders) {
                $made[] = DB::transaction(fn() => $this->build($brand, Carbon::parse($from), $orders->pluck('id')->all(), $adjustments(), $early));
            }
            return $made;
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS l', [$lock]);
        }
    }

    /** Caller is in a transaction. $adjustments: a query of what waits to be added or taken off. */
    protected function build(Store $brand, Carbon $start, array $orderIds, $adjustments, bool $early): StoreStatement
    {
        $statement = StoreStatement::create([
            'store_id' => $brand->id, 'period_from' => $start->toDateString(), 'period_to' => $start->copy()->endOfWeek()->toDateString(),
            'seq' => (int)StoreStatement::where('store_id', $brand->id)->whereDate('period_from', $start->toDateString())->max('seq') + 1,
            'early' => $early, 'due_at' => now()->addDays(StoreSettings::all()['statement_due_days'])->endOfDay(), 'status' => StoreStatement::DUE,
        ]);
        StoreOrder::withoutGlobalScopes()->whereIn('id', $orderIds)->whereNull('statement_id')->update(['statement_id' => $statement->id]);
        $lines = StoreOrder::withoutGlobalScopes()->where('statement_id', $statement->id)->get();
        $owed = round((float)$lines->sum('owed_to_eride'), 2);
        $commission = (float)$lines->sum('commission');
        $delivery = (float)$lines->filter(fn($o) => $o->isDelivery() && !$o->byStore())->sum(fn($o) => max(0, (float)$o->delivery_fee - (float)$o->eride_received));
        $rows = $adjustments->lockForUpdate()->get();
        $credits = round((float)$rows->sum('amount'), 2);
        StoreAdjustment::whereIn('id', $rows->pluck('id'))->update(['settled_in' => StoreAdjustment::IN_STATEMENT, 'statement_id' => $statement->id]);
        $total = max(0, round($owed - $credits, 2));
        $statement->fill(['orders_count' => $lines->count(), 'delivery_fees' => min($delivery, $owed), 'commission' => $commission,
            'other' => max(0, round($owed - min($delivery, $owed) - $commission, 2)), 'credits' => $credits, 'amount' => $total]);
        if ($credits > $owed) {
            // More to receive than to pay: the rest waits for the next one.
            StoreAdjustment::create(['store_id' => $brand->id, 'amount' => round($credits - $owed, 2), 'reason' => 'carried']);
        }
        if ($total < 1) {
            $statement->fill(['status' => StoreStatement::PAID, 'paid_at' => now(), 'reference' => 'Nothing owed']);
        }
        $statement->save();
        return $statement;
    }

    /** Statements taken out of what E-Ride holds for the business, when it is enough (a setting). Returns how many. */
    public function payFromBalance(): int
    {
        if (!StoreSettings::all()['statement_from_balance']) {
            return 0;
        }
        $paid = 0;
        foreach (StoreStatement::where('status', StoreStatement::DUE)->orderBy('period_from')->orderBy('seq')->get() as $statement) {
            DB::transaction(function () use ($statement, &$paid) {
                $s = StoreStatement::whereKey($statement->id)->lockForUpdate()->first();
                $brand = Store::withTrashed()->whereKey($s->store_id)->lockForUpdate()->first();
                if ($s->status !== StoreStatement::DUE || !$brand || $brand->balance() < $s->amount) {
                    return;
                }
                $week = $s->period_from->format('d M') . ' - ' . $s->period_to->format('d M Y');
                StorePayout::create(['store_id' => $brand->id, 'amount' => $s->amount, 'method' => 'E-Ride statement', 'reference' => $week, 'note' => 'Taken for the statement of ' . $week]);
                $this->markPaid($s, 'Taken from what E-Ride holds', null);
                $paid++;
            });
        }
        return $paid;
    }

    /** The checkout link at E-Ride's own Fapshi, for the owner. */
    public function payLink(StoreStatement $statement, User $owner): string
    {
        if ($statement->status !== StoreStatement::DUE) {
            throw ValidationException::withMessages(['statement' => translate('This statement is already paid.')]);
        }
        $info = new PaymentInfo(
            hook: self::HOOK,
            currencyCode: businessConfig('currency_code')?->value ?? 'XAF',
            paymentMethod: 'fapshi',
            paymentPlatform: 'web',
            payerId: $owner->id,
            receiverId: '100',
            additionalData: [
                'business_name' => businessConfig('business_name')?->value,
                'business_logo' => dynamicStorage('storage/app/public/business') . '/' . businessConfig('header_logo')?->value,
            ],
            paymentAmount: (float)ceil($statement->amount),
            externalRedirectLink: route('partner.payments'),
            attribute: self::ATTRIBUTE,
            attributeId: $statement->id,
        );
        $payer = new Payer(name: $owner->first_name, email: $owner->email, phone: $owner->phone ?? '', address: '');
        $link = $this->generate_link($payer, $info, new Receiver('receiver_name', 'example.png'));
        if (!$link) {
            throw ValidationException::withMessages(['statement' => translate('Mobile Money is not available right now. Try again later.')]);
        }
        return $link;
    }

    /** The payment hook, once E-Ride's Fapshi confirmed the money. */
    public function onGatewayPaid(PaymentRequest $paymentRequest): void
    {
        if (!(int)$paymentRequest->is_paid) {
            return;
        }
        $statement = StoreStatement::find($paymentRequest->attribute_id);
        if ($statement && (float)$paymentRequest->payment_amount + 0.5 >= (float)$statement->amount) {
            $this->markPaid($statement, 'Fapshi ' . ($paymentRequest->transaction_id ?? $paymentRequest->id), null);
        }
    }

    /** Paid (online, or marked by an admin). Lifts the pause when nothing else is late. */
    public function markPaid(StoreStatement $statement, string $reference, ?string $byUserId): StoreStatement
    {
        DB::transaction(function () use ($statement, $reference, $byUserId) {
            $s = StoreStatement::whereKey($statement->id)->lockForUpdate()->first();
            if ($s->status !== StoreStatement::PAID) {
                $s->update(['status' => StoreStatement::PAID, 'paid_at' => now(), 'reference' => Str::limit(trim($reference), 110, '') ?: null, 'paid_by' => $byUserId]);
            }
        });
        $brand = $statement->store()->withTrashed()->first();
        if ($brand?->statement_paused_at && !$this->late($brand)->exists()) {
            $brand->forceFill(['statement_paused_at' => null])->save();
        }
        $brand && $this->markLimit($brand);
        return $statement->fresh();
    }

    protected function late(Store $brand, ?CarbonInterface $now = null)
    {
        $days = StoreSettings::all()['statement_pause_days'];
        return StoreStatement::where('store_id', $brand->id)->where('status', StoreStatement::DUE)
            ->where('due_at', '<', Carbon::instance($now ?? now())->subDays($days));
    }

    /** Owes more than its limit: held; back under it: free again. Returns whether it is held. */
    public function markLimit(Store $brand): bool
    {
        $limit = StoreMoney::limit($brand);
        $over = $limit !== null && StoreMoney::owed($brand)['total'] > $limit;
        if ($over !== ($brand->limit_reached_at !== null)) {
            $brand->forceFill(['limit_reached_at' => $over ? now() : null])->save();
        }
        return $over;
    }

    /** Every business with its own Fapshi, or held for its limit. Returns how many are newly held. */
    public function markLimits(): int
    {
        $new = 0;
        Store::whereNull('parent_id')->where(fn($q) => $q->where('own_payments', 1)->orWhereNotNull('limit_reached_at'))->get()
            ->each(function (Store $brand) use (&$new) {
                $before = $brand->limit_reached_at !== null;
                $new += $this->markLimit($brand) && !$before ? 1 : 0;
            });
        return $new;
    }

    /** Statements late beyond the allowed days: the business is held. Returns how many newly held. */
    public function pauseLate(?CarbonInterface $now = null): int
    {
        $paused = 0;
        StoreStatement::where('status', StoreStatement::DUE)->pluck('store_id')->unique()->each(function ($brandId) use ($now, &$paused) {
            $brand = Store::find($brandId);
            if ($brand && !$brand->statement_paused_at && $this->late($brand, $now)->exists()) {
                $brand->forceFill(['statement_paused_at' => now()])->save();
                $paused++;
            }
        });
        return $paused;
    }
}
