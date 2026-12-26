<?php

namespace Modules\StoreManagement\Lib;

use Illuminate\Support\Facades\DB;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreAdjustment;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Entities\StoreStatement;

/**
 * Whose money is whose in Food & Shops.
 *
 * The customer pays once (items + delivery), into the partner's own Fapshi or E-Ride's. Of an order:
 *   the store's   items, less E-Ride's percentage, the reseller, and what it covers of a rider's fare
 *   the driver's  the delivery fare less E-Ride's commission (paid by E-Ride)
 *   E-Ride's      its commission on the delivery, its percentage of the items, its part of a shop's own delivery fee
 * A refund comes off what the store earns, unless the rider or E-Ride pays for it: then the store is given it back.
 */
class StoreMoney
{
    // ------------------------------------------------------------ rates

    /** E-Ride's part of the items for a store, in percent: its own, else the general setting. */
    public static function commissionPercent(Store $store): float
    {
        return round(min(100, max(0, (float)($store->brand()->commission_pct ?? StoreSettings::all()['commission_percent']))), 2);
    }

    /** The Mobile Money fee added on top when a customer pays a store's own Fapshi (whole francs). */
    public static function payFee(float $amount): int
    {
        $s = StoreSettings::all();
        return $s['fee_payer'] === 'customer' ? \Modules\Gateways\Services\FapshiClient::feeOnTop($amount, $s['fee_percent']) : 0;
    }

    /** What the customer sees added on top of this amount at this store, whoever's Fapshi takes it. */
    public static function shownFee(float $amount, bool $ownFapshi): int
    {
        static $eride = null; // read once: a list shows many orders
        return $ownFapshi ? self::payFee($amount) : ($eride ??= app(\Modules\Gateways\Services\FapshiClient::class))->surchargeFor($amount);
    }

    /** The most a partner may owe E-Ride. Null: no limit. */
    public static function limit(Store $brand): ?float
    {
        $limit = (float)($brand->owed_limit ?? StoreSettings::all()['owed_limit']);
        return $limit > 0 ? $limit : null;
    }

    // ------------------------------------------------------------ what a partner owes

    /**
     * What this partner owes E-Ride now, for orders paid into its own Fapshi.
     * @return array{due: float, late: float, unbilled: float, credits: float, total: float}
     */
    public static function owed(Store $store): array
    {
        $brand = $store->brand();
        $statements = StoreStatement::withoutGlobalScopes()->where('store_id', $brand->id)->where('status', StoreStatement::DUE)->get(['amount', 'due_at']);
        $unbilled = (float)self::unbilled($brand)->sum('owed_to_eride');
        $credits = (float)StoreAdjustment::where('store_id', $brand->id)->whereNull('settled_in')->sum('amount');
        $due = (float)$statements->sum('amount');
        return [
            'due' => round($due, 2),
            'late' => round((float)$statements->filter(fn($s) => $s->due_at->isPast())->sum('amount'), 2),
            'unbilled' => round($unbilled, 2),
            'credits' => round($credits, 2),
            'total' => round(max(0, $due + $unbilled - $credits), 2),
        ];
    }

    /** Orders paid to this partner whose money is final and that are on no statement yet. */
    public static function unbilled(Store $brand)
    {
        return StoreOrder::withoutGlobalScopes()->whereIn('store_id', $brand->kitchens()->pluck('id'))
            ->where('paid_to', StoreOrder::PAID_TO_SHOP)->whereNull('statement_id')->whereNotNull('settled_at');
    }

    // ------------------------------------------------------------ late, or over its limit

    /** Why this partner is held: statement (late), limit (owes too much), refund (not sent in time). @return string[] */
    public static function heldFor(Store $store): array
    {
        $brand = $store->brand();
        return array_values(array_filter([
            $brand->statement_paused_at ? 'statement' : null,
            $brand->limit_reached_at ? 'limit' : null,
            $brand->refund_late_at ? 'refund' : null,
        ]));
    }

    /** Held, and the setting says: its customers pay E-Ride's Fapshi until it is settled. */
    public static function fallsBack(Store $store): bool
    {
        return StoreSettings::all()['late_action'] === 'fallback' && self::heldFor($store) !== [];
    }

    /** Why it takes no app orders now, for staff and the partner; null when it does. */
    public static function refusal(Store $store): ?string
    {
        $s = StoreSettings::all();
        if ($s['late_action'] === 'pause' && self::heldFor($store) !== []) {
            return 'held';
        }
        $brand = $store->brand();
        return $s['own_payments_required'] && !$brand->own_payments_exempt && !$brand->connected() ? 'own_fapshi' : null;
    }

    // ------------------------------------------------------------ one order

    /** Agreed refunds of an order and what the store was given back for them. @return array{refunded: float, credits: float, charges: float} */
    public static function refundsOf(StoreOrder $order): array
    {
        $r = StoreRefund::withoutGlobalScopes()->where('store_order_id', $order->id)->whereIn('status', StoreRefund::AGREED)
            ->where('source', '!=', StoreRefund::LATE_PAYMENT)
            ->selectRaw('COALESCE(SUM(amount), 0) AS a, COALESCE(SUM(store_credit), 0) AS c, COALESCE(SUM(driver_charge), 0) AS d')->toBase()->first();
        return ['refunded' => round((float)$r->a, 2), 'credits' => round((float)$r->c, 2), 'charges' => round((float)$r->d, 2)];
    }

    /** What the rider of this order earned, booked when they picked it up. */
    public static function driverPart(StoreOrder $order): float
    {
        if (!$order->trip_request_id) {
            return 0.0;
        }
        return round((float)DB::table('transactions')->where('attribute', 'driver_earning')->where('attribute_id', $order->trip_request_id)
            ->where('account', 'receivable_balance')->sum('credit'), 2);
    }

    /**
     * Who gets what of an order whose money is final (delivered, or a failed delivery decided). Caller saves.
     * The items a refund takes from the store carry no percentage and no reseller.
     */
    public static function split(StoreOrder $order): void
    {
        $r = self::refundsOf($order);
        if (!in_array($order->status, [StoreOrder::DELIVERED, StoreOrder::DELIVERY_FAILED], true)) {
            // Stopped before anybody had it: nothing is earned but what E-Ride gives the store for the food.
            $order->partner_earning = $r['credits'];
            $order->owed_to_eride = 0;
            $order->eride_part = -$r['credits'];
            return;
        }
        $items = (float)$order->items_subtotal;
        $net = max(0, $items - max(0, $r['refunded'] - $r['credits']));
        if (!$order->reseller_payout_id) {
            $order->reseller_commission = $order->reseller_id && $order->reseller_pct && $order->status === StoreOrder::DELIVERED
                ? round($net * (float)$order->reseller_pct / 100) : 0;
        }
        $order->commission = $order->onRoomBill() ? 0 : round($net * (float)$order->commission_pct / 100);
        $driver = self::driverPart($order);
        if ($order->byStore()) {
            $order->own_delivery_share = round((float)$order->delivery_fee * StoreSettings::all()['own_delivery_share_percent'] / 100, 2);
            $delivery = (float)$order->own_delivery_share;
        } else {
            // The rider's fare: what the customer paid for delivery, and what the store covers of it.
            $delivery = $order->isDelivery() ? $order->riderFare() : 0;
        }
        $base = $delivery + (float)$order->reseller_commission + (float)$order->commission;
        $order->partner_earning = round((float)$order->total - $base - $r['refunded'] + $r['credits'], 2);
        $order->driver_part = round($driver - $r['charges'], 2);
        $order->eride_part = round($delivery - $driver + (float)$order->commission - $r['credits'] + $r['charges'], 2);
        $order->owed_to_eride = $order->paid_to === StoreOrder::PAID_TO_SHOP ? max(0, round($base - (float)$order->eride_received, 2)) : 0;
    }

    /**
     * After a refund: the parts again. An order already on a statement keeps its line there; the
     * difference goes on the next one.
     */
    public static function again(StoreOrder $order, ?StoreRefund $refund = null): void
    {
        $before = (float)$order->owed_to_eride;
        self::split($order);
        $change = round($before - (float)$order->owed_to_eride, 2);
        if ($order->statement_id && abs($change) >= 1) {
            StoreAdjustment::create(['store_id' => $order->store->brand()->id, 'store_order_id' => $order->id, 'store_refund_id' => $refund?->id,
                'amount' => $change, 'reason' => 'rates_changed']);
        }
    }
}
