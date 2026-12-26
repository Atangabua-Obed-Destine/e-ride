<?php

namespace Modules\StoreManagement\Transformers;

use App\Lib\PrivateFiles;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Lib\StoreSettings;
use Modules\StoreManagement\Service\StoreRefundService;

/** An order's refund as its customer sees it. */
class RefundPresenter
{
    /** Whether the customer may ask, and the last refund. Null when neither. */
    public static function forCustomer(StoreOrder $order): ?array
    {
        $service = app(StoreRefundService::class);
        $can = $service->canAsk($order);
        $all = $order->refunds()->get();
        $r = $all->first(fn(StoreRefund $r) => $r->isOpen()) ?? $all->first(fn(StoreRefund $r) => $r->status !== StoreRefund::WITHDRAWN);
        if (!$can['ok'] && !$can['from'] && !$r) {
            return null;
        }
        $s = StoreSettings::all();
        return [
            'can_ask' => $can['ok'],
            // Not delivered yet: from when it may be asked. Delivered: until when.
            'ask_from' => $can['from']?->toIso8601String(),
            'ask_until' => $can['until']?->toIso8601String(),
            'most' => $can['ok'] ? $service->refundable($order) : 0,
            'reasons' => $can['ok'] ? array_map(fn($k) => ['key' => $k, 'label' => translate(StoreRefund::REASONS[$k])], $service->reasonKeys($order)) : [],
            'photo' => $order->status === StoreOrder::DELIVERED ? $s['refund_photo'] : ($s['refund_photo'] === 'off' ? 'off' : 'optional'),
            'answer_hours' => $s['refund_answer_hours'],
            'phone' => $order->customer?->phone,
            'phone_name' => trim($order->customer?->first_name . ' ' . $order->customer?->last_name),
            'current' => $r ? self::one($r, $order) : null,
        ];
    }

    public static function one(StoreRefund $r, StoreOrder $order): array
    {
        $by = $r->sender === StoreRefund::BY_STORE ? ($order->store?->displayName() ?? translate('The store')) : 'E-Ride';
        $amount = getCurrencyFormat($r->amount ?: $r->asked_amount);
        [$title, $text] = match ($r->status) {
            StoreRefund::ASKED => [translate(key: 'You asked for {amount} back', replace: ['amount' => $amount]),
                translate(key: '{store} answers before {time}. If they refuse or do not answer, E-Ride decides.', replace: ['store' => $order->store?->displayName() ?? '', 'time' => $r->answer_by?->translatedFormat('j M, H:i')])],
            StoreRefund::TO_DECIDE => [translate('E-Ride is looking at your refund'), translate('We look at what happened, ask the store and the rider, and answer you here.')],
            StoreRefund::TO_SEND => [translate(key: 'You get {amount} back', replace: ['amount' => $amount]),
                translate(key: '{by} sends it by Mobile Money to {phone}, before {time}.', replace: ['by' => $by, 'phone' => (string)$r->phone, 'time' => $r->send_by?->translatedFormat('j M, H:i')])],
            StoreRefund::SENT => [translate(key: '{amount} was sent to you', replace: ['amount' => $amount]),
                translate(key: '{by} sent it by Mobile Money to {phone}. Reference: {ref}.', replace: ['by' => $by, 'phone' => (string)$r->phone, 'ref' => (string)$r->sent_ref])],
            StoreRefund::DISPUTED => [translate('You did not get the money'), translate(key: 'E-Ride is checking with {by} and will answer you here.', replace: ['by' => $by])],
            StoreRefund::DONE => [translate(key: 'You got {amount} back', replace: ['amount' => $amount]),
                $r->sent_ref === 'wallet' ? translate('The money is back in your E-Ride account.')
                    : translate(key: 'Sent by Mobile Money to {phone} on {date}. Reference: {ref}.', replace: ['phone' => (string)$r->phone, 'date' => $r->sent_at?->translatedFormat('j M Y') ?? '', 'ref' => (string)$r->sent_ref])],
            StoreRefund::REFUSED => [translate('Your refund was not accepted'), ''],
            default => ['', ''],
        };
        return [
            'id' => $r->id,
            'status' => $r->status,
            'title' => $title,
            'text' => $text,
            'amount' => $r->amount ?: $r->asked_amount,
            'asked_amount' => $r->asked_amount,
            'asked' => $r->source === StoreRefund::CUSTOMER,
            'reason' => $r->reason ? translate(StoreRefund::REASONS[$r->reason] ?? $r->reason) : null,
            'comment' => $r->source === StoreRefund::CUSTOMER ? $r->comment : null,
            'items' => $r->asked_items ? array_map(fn($i) => $i['quantity'] . 'x ' . $i['name'], $r->asked_items) : null,
            'photos' => PrivateFiles::urls('store/refund', $r->photos),
            'store_words' => $r->store_answer === 'refused' ? $r->store_words : null,
            'note' => $r->note,
            'phone' => $r->phone,
            'phone_name' => $r->phone_name,
            'can_change_number' => in_array($r->status, [StoreRefund::ASKED, StoreRefund::TO_DECIDE, StoreRefund::TO_SEND, StoreRefund::DISPUTED], true),
            'can_withdraw' => $r->source === StoreRefund::CUSTOMER && in_array($r->status, [StoreRefund::ASKED, StoreRefund::TO_DECIDE], true),
            'can_confirm' => $r->status === StoreRefund::SENT,
            'sent_at' => $r->sent_at?->toIso8601String(),
            'reference' => $r->sent_ref === 'wallet' ? null : $r->sent_ref,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
