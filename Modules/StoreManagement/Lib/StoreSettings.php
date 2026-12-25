<?php

namespace Modules\StoreManagement\Lib;

/** Food & Shops settings (Business Setup > Food & Shops), with defaults. */
class StoreSettings
{
    public static function all(): array
    {
        $get = fn(string $key, $default) => businessConfig($key, STORE_SETTINGS)?->value ?? $default;
        return [
            'status' => (string)$get('store_ordering_status', '0') === '1',
            'service_label' => (string)$get('store_service_label', 'Food & Shops'),
            'partner_response_minutes' => (int)$get('store_partner_response_minutes', 5),
            'rider_lead_minutes' => (int)$get('store_rider_lead_minutes', 10),
            'parcel_weight' => (float)$get('store_order_parcel_weight', 1),
            'parcel_category_id' => $get('store_order_parcel_category_id', null),
            // Refunds (StoreRefundService). On: customers ask for their money in the app. A paid order that is
            // stopped always gives the money back, whatever this says.
            'refund_status' => (string)$get('store_refunds_on', '1') === '1',
            'refund_ask_hours' => min(720, max(1, (int)$get('store_refund_ask_hours', 48))),
            // Still not there this long after it should have been ready: the customer may ask.
            'refund_late_minutes' => min(600, max(15, (int)$get('store_refund_late_minutes', 60))),
            'refund_answer_hours' => min(168, max(1, (int)$get('store_refund_answer_hours', 24))),
            'refund_no_answer' => $get('store_refund_no_answer', 'eride') === 'accept' ? 'accept' : 'eride',
            'refund_send_hours' => min(336, max(1, (int)$get('store_refund_send_hours', 48))),
            'refund_close_days' => min(30, max(1, (int)$get('store_refund_close_days', 3))),
            'refund_photo' => in_array($p = $get('store_refund_photo', 'optional'), ['off', 'optional', 'required'], true) ? $p : 'optional',
            // Give back the Mobile Money fee too (Fapshi keeps it, so somebody pays it twice).
            'refund_fee_back' => (string)$get('store_refund_fee_back', '0') === '1',
            // How much of a refund a rider at fault pays, suggested to staff.
            'refund_rider_percent' => min(100, max(0, (float)$get('store_refund_rider_percent', 100))),
            // A store may stop a paid order it can no longer make (ran out, power cut); the customer gets it all back.
            'store_cancels_paid' => (string)$get('store_cancels_paid', '1') === '1',
            // No rider came and the store stopped a paid order: who pays for the food already made.
            'no_rider_bearer' => $get('store_no_rider_bearer', 'store') === 'eride' ? 'eride' : 'store',
            // A failed delivery through the store's fault: it also pays the rider who came.
            'failed_fee_on_store' => (string)$get('store_failed_fee_on_store', '1') === '1',
            // "The shop brings it": a store's own staff deliver close by.
            'own_delivery_status' => (string)$get('store_own_delivery_status', '1') === '1',
            'own_delivery_max_km' => max(0.1, (float)$get('store_own_delivery_max_km', 1)),
            // E-Ride's part of the store's own delivery fee, in percent (0 = the store keeps it all).
            'own_delivery_share_percent' => min(100, max(0, (float)$get('store_own_delivery_share_percent', 0))),
            // "My riders": a store's deliveries ring the riders it chose first, or only them.
            'my_riders_status' => (string)$get('store_my_riders_status', '1') === '1',
            'my_riders_first_seconds' => max(20, (int)$get('store_my_riders_first_seconds', 60)),
            // Resellers: people who share a store's link and earn a % of the items of the orders it brings.
            'reseller_status' => (string)$get('store_reseller_status', '1') === '1',
            'reseller_min_percent' => min(100, max(0, (float)$get('store_reseller_min_percent', 2))),
            'reseller_max_percent' => min(100, max(1, (float)$get('store_reseller_max_percent', 30))),
            // Days a tap on a reseller's link counts for that store (the last link tapped wins).
            'reseller_window_days' => min(60, max(1, (int)$get('store_reseller_window_days', 7))),
            // E-Ride pays a reseller once they are owed at least this much.
            'reseller_min_payout' => max(0, (float)$get('store_reseller_min_payout', 1000)),
            // Businesses with their own Fapshi: may they connect it, days to pay the weekly statement,
            // and days late before app orders pause.
            'own_payments_status' => (string)$get('store_own_payments_status', '1') === '1',
            'statement_due_days' => min(14, max(1, (int)$get('store_statement_due_days', 3))),
            'statement_pause_days' => min(30, max(1, (int)$get('store_statement_pause_days', 7))),
            // Off: a business without its own Fapshi uses E-Ride's. On: it takes no app orders until it has one.
            'own_payments_required' => (string)$get('store_own_payments_required', '0') === '1',
            // The most a business may owe E-Ride (0 = no limit), and from how much of it it is warned.
            'owed_limit' => max(0, (float)$get('store_owed_limit', 50000)),
            'owed_warn_percent' => min(100, max(10, (int)$get('store_owed_warn_percent', 80))),
            // Late, or over the limit: fallback (customers pay E-Ride's Fapshi until settled), pause (no app orders) or nothing.
            'late_action' => in_array($a = $get('store_late_action', 'fallback'), ['fallback', 'pause', 'nothing'], true) ? $a : 'fallback',
            // Take a statement out of what E-Ride holds for the business, when it is enough.
            'statement_from_balance' => (string)$get('store_statement_from_balance', '1') === '1',
            // The Mobile Money fee when a business's own Fapshi is paid: added for the customer, or the store's.
            'fee_payer' => $get('store_fee_payer', 'customer') === 'store' ? 'store' : 'customer',
            'fee_percent' => min(20, max(0, (float)$get('store_fee_percent', 3))),
            // E-Ride's part of the items (each business may have its own).
            'commission_percent' => min(100, max(0, (float)$get('store_commission_percent', 0))),
            // Every night: payments of the last days read again at each business's Fapshi.
            'payment_check' => (string)$get('store_payment_check', '1') === '1',
            'payment_check_days' => min(30, max(1, (int)$get('store_payment_check_days', 3))),
        ];
    }

    /**
     * Whether customers can ask for their money in the app. The money of a paid
     * order that is stopped goes back by Mobile Money even when this is off.
     */
    public static function refunds(): bool
    {
        return self::all()['refund_status'];
    }

    public static function enabled(): bool
    {
        return self::all()['status'];
    }
}
