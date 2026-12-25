<?php

namespace Modules\StoreManagement\Service;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\AdminModule\Entities\AdminNotification;
use Modules\Gateways\Traits\SmsGatewayForMessage;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreAdjustment;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StorePayment;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Entities\StoreRefundEvent;
use Modules\StoreManagement\Lib\StoreMoney;
use Modules\StoreManagement\Lib\StoreSettings;
use Modules\StoreManagement\Service\Interfaces\StoreOrderServiceInterface;
use Modules\TransactionManagement\Entities\Transaction;
use Modules\TransactionManagement\Traits\TransactionTrait;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Entities\UserAccount;
use Throwable;

/**
 * Money back to customers of Food & Shops (E-Ride, 2026-12-25: a refund is required).
 *
 *  - A paid order that is stopped gives the money back at once, by itself.
 *  - Otherwise the customer asks, with a reason. The partner answers; what went wrong on the way with an
 *    E-Ride rider goes straight to E-Ride. Refused, or no answer: E-Ride decides.
 *  - Whoever holds the money sends it by Mobile Money (the partner from its own Fapshi, or E-Ride) and
 *    writes the reference. The customer says whether it came. Fapshi has no refund call of its own.
 *  - Who pays in the end is separate: a store that sent money the rider or E-Ride pays for is given it
 *    back on its next statement, and the rider's part is charged to the rider.
 *
 * Every change takes the order's lock, and is kept in store_refund_events.
 */
class StoreRefundService
{
    public const MAX_PHOTOS = 3;

    // ------------------------------------------------------------ may the customer ask

    /** What can still be given back of this order. */
    public function refundable(StoreOrder $order): float
    {
        $fee = StoreSettings::all()['refund_fee_back'] ? (float)$order->pay_fee : 0;
        return round(max(0, (float)$order->total + $fee - StoreMoney::refundsOf($order)['refunded']), 2);
    }

    /** Until when (or from when) the customer may ask. @return array{ok: bool, from: ?Carbon, until: ?Carbon} */
    public function canAsk(StoreOrder $order): array
    {
        $no = ['ok' => false, 'from' => null, 'until' => null];
        $s = StoreSettings::all();
        if (!$s['refund_status'] || $order->payment_status !== StoreOrder::PAID || $order->onRoomBill()) {
            return $no;
        }
        if ($order->refunds()->where(fn($q) => $q->whereIn('status', StoreRefund::OPEN)
            ->orWhere(fn($w) => $w->where('source', StoreRefund::CUSTOMER)->where('status', '!=', StoreRefund::WITHDRAWN)))->exists()) {
            return $no;
        }
        if ($order->status === StoreOrder::DELIVERED) {
            $until = $order->delivered_at?->copy()->addHours($s['refund_ask_hours']);
            return ['ok' => (bool)$until?->isFuture(), 'from' => null, 'until' => $until];
        }
        if (in_array($order->status, [StoreOrder::ACCEPTED, StoreOrder::RIDER_REQUESTED, StoreOrder::PICKED_UP], true)) {
            $from = ($order->ready_at ?? $order->accepted_at ?? $order->paid_at)?->copy()->addMinutes($s['refund_late_minutes']);
            return ['ok' => (bool)$from?->isPast(), 'from' => $from, 'until' => null];
        }
        return $no;
    }

    /** The reasons that make sense for this order. @return string[] */
    public function reasonKeys(StoreOrder $order): array
    {
        $over = $order->status === StoreOrder::DELIVERED;
        if ($order->isDelivery() || $order->isRoom()) {
            return $over ? ['missing', 'wrong', 'bad', 'damaged', 'too_late', 'never_came', 'other'] : ['never_came', 'other'];
        }
        return $over ? ['missing', 'wrong', 'bad', 'closed', 'not_ready', 'other'] : ['closed', 'not_ready', 'other'];
    }

    // ------------------------------------------------------------ the customer

    /**
     * The customer asks for the money, for the whole order or some of its items.
     *
     * @param array $data reason, comment, items ([['id' => line id, 'quantity' => n]]), phone, name, photos (uploads)
     * @throws ValidationException
     */
    public function ask(StoreOrder $order, User $customer, array $data): StoreRefund
    {
        $settings = StoreSettings::all();
        $photos = array_values(array_filter((array)($data['photos'] ?? []), fn($p) => $p instanceof UploadedFile));
        $refund = $this->onOrder($order, function (StoreOrder $order) use ($customer, $data, $photos, $settings) {
            // Asked twice (a lost answer, two taps): the first one stands.
            if ($same = $order->refunds()->where('source', StoreRefund::CUSTOMER)->whereIn('status', StoreRefund::OPEN)->first()) {
                return $same;
            }
            if (!$this->canAsk($order)['ok']) {
                $this->fail('order', translate('You cannot ask for a refund of this order here. Write to E-Ride support if there is a problem.'));
            }
            $reason = (string)($data['reason'] ?? '');
            $words = Str::limit(trim((string)($data['comment'] ?? '')), 590, '');
            if (!in_array($reason, $this->reasonKeys($order), true)) {
                $this->fail('reason', translate('Choose what happened.'));
            }
            if ($reason === 'other' && $words === '') {
                $this->fail('comment', translate('Tell us what happened.'));
            }
            if ($settings['refund_photo'] === 'required' && !$photos && $order->status === StoreOrder::DELIVERED && $reason !== 'never_came') {
                $this->fail('photos', translate('Add a photo of what you received.'));
            }
            [$items, $amount] = $this->askedFor($order, $data['items'] ?? null);
            $toEride = in_array($reason, StoreRefund::DELIVERY_REASONS, true) && $order->isDelivery() && !$order->byStore();
            $names = $settings['refund_photo'] === 'off' ? [] : array_map(fn($p) => fileUploader('store/refund/', APPLICATION_IMAGE_FORMAT, $p), array_slice($photos, 0, self::MAX_PHOTOS));
            $refund = $this->create($order, StoreRefund::CUSTOMER, $toEride ? StoreRefund::TO_DECIDE : StoreRefund::ASKED, $amount, [
                'reason' => $reason, 'comment' => $words ?: null, 'asked_items' => $items, 'photos' => $names ?: null,
                'phone' => trim((string)($data['phone'] ?? '')) ?: $customer->phone,
                'phone_name' => trim((string)($data['name'] ?? '')) ?: trim($customer->first_name . ' ' . $customer->last_name),
                'answer_by' => $toEride ? null : now()->addHours($settings['refund_answer_hours']),
            ]);
            $this->event($refund, 'customer', 'asked', $customer->id, $amount, trim(translate(StoreRefund::REASONS[$reason]) . ($words ? ': ' . $words : '')));
            $toEride ? $this->tellStaff($order, 'A customer asks for a food refund') : DB::afterCommit(fn() => $this->tellStore($refund, 'asked'));
            return $refund;
        });
        return $refund->fresh();
    }

    /** @return array{0: ?array, 1: float} the lines asked for (null: the whole order) and what they cost */
    private function askedFor(StoreOrder $order, mixed $wanted): array
    {
        $most = $this->refundable($order);
        if (!is_array($wanted) || !$wanted) {
            return [null, $most];
        }
        $lines = $order->items()->get()->keyBy('id');
        $items = [];
        $amount = 0;
        foreach ($wanted as $w) {
            $line = $lines->get((int)($w['id'] ?? 0));
            $qty = $line ? max(0, min((int)$line->quantity, (int)($w['quantity'] ?? $line->quantity))) : 0;
            if ($qty > 0 && !isset($items[$line->id])) {
                $items[$line->id] = ['id' => $line->id, 'name' => $line->name, 'quantity' => $qty, 'amount' => round($line->unit_price * $qty, 2)];
                $amount += $line->unit_price * $qty;
            }
        }
        if (!$items) {
            $this->fail('items', translate('Choose what was wrong in your order.'));
        }
        return [array_values($items), round(min($amount, $most), 2)];
    }

    /** The customer sends the money somewhere else, until it is sent. */
    public function number(StoreRefund $refund, User $customer, string $phone, string $name): StoreRefund
    {
        return $this->onRefund($refund, function (StoreRefund $r) use ($customer, $phone, $name) {
            if (!in_array($r->status, [StoreRefund::ASKED, StoreRefund::TO_DECIDE, StoreRefund::TO_SEND, StoreRefund::DISPUTED], true)) {
                $this->fail('phone', translate('The money was already sent.'));
            }
            $r->fill(['phone' => trim($phone), 'phone_name' => trim($name) ?: $r->phone_name])->save();
            $this->event($r, 'customer', 'number', $customer->id, null, $r->phone . ' · ' . $r->phone_name);
        });
    }

    public function withdraw(StoreRefund $refund, User $customer): StoreRefund
    {
        return $this->onRefund($refund, function (StoreRefund $r) use ($customer) {
            if ($r->source !== StoreRefund::CUSTOMER || !in_array($r->status, [StoreRefund::ASKED, StoreRefund::TO_DECIDE], true)) {
                $this->fail('refund', translate('This request can no longer be taken back.'));
            }
            $r->fill(['status' => StoreRefund::WITHDRAWN, 'closed_at' => now()])->save();
            $this->event($r, 'customer', 'withdrawn', $customer->id);
        });
    }

    /** "I have the money", or "It did not come". */
    public function customerSays(StoreRefund $refund, User $customer, bool $came, ?string $words = null): StoreRefund
    {
        return $this->onRefund($refund, function (StoreRefund $r, StoreOrder $order) use ($customer, $came, $words) {
            if ($came && in_array($r->status, [StoreRefund::SENT, StoreRefund::DISPUTED], true)) {
                $r->fill(['status' => StoreRefund::DONE, 'received_at' => now(), 'closed_at' => now()])->save();
                $this->event($r, 'customer', 'received', $customer->id, $r->amount);
            } elseif (!$came && $r->status === StoreRefund::SENT) {
                $words = Str::limit(trim((string)$words), 290, '');
                $r->fill(['status' => StoreRefund::DISPUTED, 'not_received_at' => now(), 'not_received_words' => $words ?: null])->save();
                $this->event($r, 'customer', 'not_received', $customer->id, null, $words);
                $this->tellStaff($order, 'A food refund did not reach the customer');
            }
        });
    }

    // ------------------------------------------------------------ the partner

    /**
     * The partner agrees (the store pays for it), or refuses in words, maybe offering less: E-Ride then decides.
     * @throws ValidationException
     */
    public function storeAnswers(StoreRefund $refund, User $by, bool $agree, ?string $words = null, ?float $offer = null): StoreRefund
    {
        return $this->onRefund($refund, function (StoreRefund $r, StoreOrder $order) use ($by, $agree, $words, $offer) {
            if ($r->status !== StoreRefund::ASKED) {
                $this->fail('refund', translate('This refund was already answered.'));
            }
            $words = Str::limit(trim((string)$words), 590, '');
            $r->fill(['store_answered_at' => now(), 'store_answered_by' => $by->id, 'store_words' => $words ?: null, 'store_answer' => $agree ? 'agreed' : 'refused']);
            if ($agree) {
                $this->event($r, 'store', 'agreed', $by->id, $r->asked_amount, $words);
                $this->grant($r, $order, $r->asked_amount, StoreRefund::BY_STORE, 0, 0);
                return;
            }
            if ($words === '') {
                $this->fail('words', translate('Say why, in a few words. E-Ride and the customer read it.'));
            }
            $offer = $offer !== null && $offer > 0 ? round(min($offer, $r->asked_amount), 2) : null;
            $r->fill(['status' => StoreRefund::TO_DECIDE, 'store_offer' => $offer])->save();
            $this->event($r, 'store', 'refused', $by->id, $offer, $words);
            $this->tellStaff($order, 'A store refused a refund: E-Ride decides');
            DB::afterCommit(fn() => $this->tellCustomer($r, 'looked_at'));
        });
    }

    /** The money left by Mobile Money, with its reference. $who: store | eride, whoever had to send it. */
    public function markSent(StoreRefund $refund, User $by, string $who, string $reference): StoreRefund
    {
        $reference = Str::limit(trim($reference), 78, '');
        $sent = $this->onRefund($refund, function (StoreRefund $r) use ($by, $who, $reference) {
            if ($r->status !== StoreRefund::TO_SEND || $r->sender !== $who) {
                $this->fail('reference', translate('This money is not waiting to be sent.'));
            }
            if (mb_strlen($reference) < 4) {
                $this->fail('reference', translate('Write the reference of the Mobile Money transfer.'));
            }
            // One transfer pays one refund.
            if (StoreRefund::withoutGlobalScopes()->where('sent_ref', $reference)->whereKeyNot($r->id)->exists()) {
                $this->fail('reference', translate('This reference is already on another refund. Check the message from your operator.'));
            }
            $r->fill(['status' => StoreRefund::SENT, 'sent_at' => now(), 'sent_ref' => $reference, 'sent_by' => $by->id])->save();
            $this->event($r, $who, 'sent', $by->id, $r->amount, $reference);
            DB::afterCommit(fn() => $this->tellCustomer($r, 'sent'));
        });
        $this->markLateStores($sent->brand_id);
        return $sent;
    }

    // ------------------------------------------------------------ E-Ride

    /**
     * What staff would normally give the store back when somebody else pays: all of it when the order was
     * brought (or tried), the food only when it was stopped before a rider had it.
     */
    public function suggestCredit(StoreOrder $order, float $amount, string $bearer): float
    {
        $moved = in_array($order->status, [StoreOrder::DELIVERED, StoreOrder::DELIVERY_FAILED, StoreOrder::PICKED_UP], true);
        if ($bearer === StoreRefund::BY_STORE) {
            // The rider came for nothing: the store pays for that too, unless the setting says E-Ride does.
            return $order->status === StoreOrder::DELIVERY_FAILED && !StoreSettings::all()['failed_fee_on_store']
                ? round(min((float)$order->delivery_fee, max(0, $amount - (float)$order->items_subtotal)), 2) : 0.0;
        }
        return round($moved ? $amount : min($amount, (float)$order->items_subtotal), 2);
    }

    /** What a rider at fault would pay. */
    public function suggestCharge(StoreOrder $order, float $amount, string $bearer): float
    {
        return $bearer === StoreRefund::BY_RIDER && $order->trip?->driver_id ? round($amount * StoreSettings::all()['refund_rider_percent'] / 100) : 0.0;
    }

    /**
     * E-Ride decides: so much back to the customer (0: none), and who pays for it.
     *
     * @param float|null $credit given back to the store; null: as suggested
     * @param float|null $charge taken from the rider; null: as suggested
     * @throws ValidationException
     */
    public function decide(StoreRefund $refund, User $by, float $amount, string $bearer, ?string $note, ?float $credit = null, ?float $charge = null): StoreRefund
    {
        return $this->onRefund($refund, function (StoreRefund $r, StoreOrder $order) use ($by, $amount, $bearer, $note, $credit, $charge) {
            if (!in_array($r->status, [StoreRefund::ASKED, StoreRefund::TO_DECIDE], true)) {
                $this->fail('refund', translate('This refund was already decided.'));
            }
            $amount = round($amount, 2);
            $note = Str::limit(trim((string)$note), 590, '');
            $most = $this->refundable($order);
            if ($amount < 0 || $amount > $most + 0.009) {
                $this->fail('amount', translate(key: 'The most that can be given back is {amount}.', replace: ['amount' => getCurrencyFormat($most)]));
            }
            $r->fill(['note' => $note ?: null, 'decided_by' => $by->id, 'decided_at' => now()]);
            if ($amount < 1) {
                if ($note === '') {
                    $this->fail('note', translate('Tell the customer why the money is not given back.'));
                }
                $r->fill(['status' => StoreRefund::REFUSED, 'amount' => 0, 'closed_at' => now()])->save();
                $this->event($r, 'eride', 'decided_no', $by->id, null, $note);
                $this->settleFailed($order);
                $order->save();
                DB::afterCommit(fn() => $this->tellCustomer($r, 'refused'));
                return;
            }
            if (!isset(StoreRefund::BEARERS[$bearer])) {
                $this->fail('bearer', translate('Choose who pays for it.'));
            }
            $driverId = $order->trip?->driver_id;
            if ($bearer === StoreRefund::BY_RIDER && !$driverId) {
                $this->fail('bearer', translate('No rider had this order.'));
            }
            $credit = round($credit ?? $this->suggestCredit($order, $amount, $bearer), 2);
            $charge = round($charge ?? $this->suggestCharge($order, $amount, $bearer), 2);
            if ($credit < 0 || $credit > $amount + 0.009) {
                $this->fail('credit', translate('The store cannot be given back more than the refund.'));
            }
            if ($charge < 0 || ($charge > 0 && $bearer !== StoreRefund::BY_RIDER)) {
                $this->fail('charge', translate('Only a rider who is at fault pays.'));
            }
            $this->event($r, 'eride', 'decided', $by->id, $amount, trim(translate(StoreRefund::BEARERS[$bearer]) . ($note ? ': ' . $note : '')));
            $this->grant($r, $order, $amount, $bearer, $credit, $charge);
            if ($r->status === StoreRefund::TO_SEND && $r->sender === StoreRefund::BY_STORE) {
                DB::afterCommit(fn() => $this->tellStore($r, 'to_send'));
            }
        });
    }

    /** Staff open a refund themselves (a call, a complaint in writing), then decide it. */
    public function openByStaff(StoreOrder $order, User $by, float $amount, string $words): StoreRefund
    {
        return $this->onOrder($order, function (StoreOrder $order) use ($by, $amount, $words) {
            if ($order->onRoomBill() || !$order->paid_at || !in_array($order->payment_status, [StoreOrder::PAID, StoreOrder::REFUNDED], true)) {
                $this->fail('order', translate('This order was not paid in E-Ride.'));
            }
            if ($order->refunds()->whereIn('status', [StoreRefund::ASKED, StoreRefund::TO_DECIDE])->exists()) {
                $this->fail('order', translate('A refund of this order is already waiting. Decide that one first.'));
            }
            $most = $this->refundable($order);
            if ($amount < 1 || $amount > $most + 0.009) {
                $this->fail('amount', translate(key: 'The most that can be given back is {amount}.', replace: ['amount' => getCurrencyFormat($most)]));
            }
            $refund = $this->create($order, StoreRefund::STAFF, StoreRefund::TO_DECIDE, round($amount, 2), ['comment' => Str::limit(trim($words), 590, '')]);
            $this->event($refund, 'eride', 'asked', $by->id, $refund->asked_amount, $refund->comment);
            return $refund;
        });
    }

    /** The store does not send it: E-Ride does, and the store owes it on its next statement. */
    public function takeOver(StoreRefund $refund, User $by): StoreRefund
    {
        $r = $this->onRefund($refund, function (StoreRefund $r) use ($by) {
            if ($r->status !== StoreRefund::TO_SEND || $r->sender !== StoreRefund::BY_STORE) {
                $this->fail('refund', translate('This money is not waiting for the store.'));
            }
            $r->fill(['sender' => StoreRefund::BY_ERIDE, 'send_by' => now()->addHours(StoreSettings::all()['refund_send_hours'])])->save();
            StoreAdjustment::create(['store_id' => $r->brand_id, 'store_order_id' => $r->store_order_id, 'store_refund_id' => $r->id,
                'amount' => -$r->amount, 'reason' => 'eride_sent_it', 'created_by' => $by->id]);
            $this->event($r, 'eride', 'taken_over', $by->id, $r->amount);
        });
        $this->markLateStores($r->brand_id);
        return $r;
    }

    /** "It did not come": staff checked. Sent after all, or it must be sent again. */
    public function settleDispute(StoreRefund $refund, User $by, bool $wasSent, ?string $note): StoreRefund
    {
        return $this->onRefund($refund, function (StoreRefund $r) use ($by, $wasSent, $note) {
            if ($r->status !== StoreRefund::DISPUTED) {
                $this->fail('refund', translate('Nothing to settle here.'));
            }
            $note = Str::limit(trim((string)$note), 590, '');
            if ($wasSent) {
                if ($note === '') {
                    $this->fail('note', translate('Tell the customer what you checked.'));
                }
                $r->fill(['status' => StoreRefund::DONE, 'note' => $note, 'closed_at' => now()])->save();
            } else {
                $r->fill(['status' => StoreRefund::TO_SEND, 'sent_at' => null, 'sent_ref' => null, 'late_told_at' => null, 'send_by' => now()->addHours(StoreSettings::all()['refund_send_hours'])])->save();
            }
            $this->event($r, 'eride', $wasSent ? 'confirmed' : 'send_again', $by->id, null, $note);
            DB::afterCommit(function () use ($r, $wasSent) {
                $this->tellCustomer($r, $wasSent ? 'checked' : 'send_again');
                if (!$wasSent && $r->sender === StoreRefund::BY_STORE) {
                    $this->tellStore($r, 'send_again');
                }
            });
        });
    }

    /** For staff: how often this happened in 90 days. */
    public function history(StoreRefund $r): array
    {
        $since = now()->subDays(90);
        $q = fn() => StoreRefund::withoutGlobalScopes()->whereKeyNot($r->id)->where('created_at', '>=', $since)->where('source', '!=', StoreRefund::LATE_PAYMENT);
        return [
            'customer_asked' => $q()->where('customer_id', $r->customer_id)->where('source', StoreRefund::CUSTOMER)->count(),
            'customer_given' => $q()->where('customer_id', $r->customer_id)->whereIn('status', StoreRefund::AGREED)->count(),
            'customer_orders' => StoreOrder::withoutGlobalScopes()->where('customer_id', $r->customer_id)->where('status', StoreOrder::DELIVERED)->count(),
            'store_refunds' => $q()->where('brand_id', $r->brand_id)->whereIn('status', StoreRefund::AGREED)->count(),
            'store_at_fault' => $q()->where('brand_id', $r->brand_id)->whereIn('status', StoreRefund::AGREED)->where('bearer', StoreRefund::BY_STORE)->count(),
            'driver_at_fault' => $r->driver_id ? $q()->where('driver_id', $r->driver_id)->where('bearer', StoreRefund::BY_RIDER)->count() : 0,
        ];
    }

    // ------------------------------------------------------------ by itself

    /**
     * A paid order was stopped: all that was paid goes back. The caller holds the order's lock, has set
     * its new status, and saves it after.
     */
    public function giveBack(StoreOrder $order, string $source, string $bearer = StoreRefund::BY_STORE, ?string $words = null, ?string $byUser = null): ?StoreRefund
    {
        $amount = $this->refundable($order);
        if ($amount < 1 || $order->onRoomBill() || !in_array($order->payment_status, [StoreOrder::PAID], true)) {
            return null;
        }
        // An ask that was waiting is answered by this.
        $refund = $order->refunds()->whereIn('status', [StoreRefund::ASKED, StoreRefund::TO_DECIDE])->first()
            ?? $this->create($order, $source, StoreRefund::TO_DECIDE, $amount);
        $this->event($refund, 'system', 'opened', $byUser, $amount, trim(translate(StoreRefund::SOURCES[$source]) . ($words ? ': ' . $words : '')));
        $this->grant($refund, $order, $amount, $bearer, $this->suggestCredit($order, $amount, $bearer), 0);
        if ($refund->sender === StoreRefund::BY_ERIDE && $refund->status === StoreRefund::TO_SEND) {
            $this->tellStaff($order, 'Send money back to a food customer');
        }
        return $refund;
    }

    /** The rider could not deliver: E-Ride looks at what happened. Caller holds the lock and saves the order. */
    public function openFailed(StoreOrder $order): void
    {
        $left = $this->refundable($order);
        if ($order->payment_status !== StoreOrder::PAID || $left < 1) {
            $this->settleFailed($order);
            return;
        }
        if ($asked = $order->refunds()->where('status', StoreRefund::ASKED)->first()) {
            $asked->fill(['status' => StoreRefund::TO_DECIDE])->save(); // no longer only between the store and the customer
            return;
        }
        if ($order->refunds()->where('status', StoreRefund::TO_DECIDE)->exists()) {
            return;
        }
        $refund = $this->create($order, StoreRefund::DELIVERY_FAILED, StoreRefund::TO_DECIDE, $left);
        $this->event($refund, 'system', 'opened', null, $left, $order->cancel_reason);
    }

    /**
     * Money that came after the order was closed, or twice: whoever received it sends it back.
     * Once per payment ($reference).
     */
    public function latePayment(StoreOrder $order, float $amount, string $reference, ?StorePayment $payment = null): ?StoreRefund
    {
        if (StoreRefund::withoutGlobalScopes()->where('payment_reference', $reference)->exists()) {
            return null;
        }
        $refund = $this->create($order, StoreRefund::LATE_PAYMENT, StoreRefund::TO_SEND, $amount, [
            'amount' => $amount, 'payment_reference' => $reference, 'store_payment_id' => $payment?->id,
            'sender' => $payment ? StoreRefund::BY_STORE : StoreRefund::BY_ERIDE, 'bearer' => $payment ? StoreRefund::BY_STORE : StoreRefund::BY_ERIDE,
            'send_by' => now()->addHours(StoreSettings::all()['refund_send_hours']),
        ]);
        $this->event($refund, 'system', 'opened', null, $amount, translate(StoreRefund::SOURCES[StoreRefund::LATE_PAYMENT]));
        $payment ? DB::afterCommit(fn() => $this->tellStore($refund, 'to_send')) : $this->tellStaff($order, 'Send money back to a food customer');
        return $refund;
    }

    /** Every two minutes: no answer in time, not sent in time, nothing said after it was sent. */
    public function tick(): array
    {
        $counts = ['unanswered' => 0, 'late' => 0, 'closed' => 0];
        $s = StoreSettings::all();
        StoreRefund::where('status', StoreRefund::ASKED)->where('answer_by', '<', now())->get()->each($this->alone(function (StoreRefund $refund) use ($s, &$counts) {
            $this->onRefund($refund, function (StoreRefund $r, StoreOrder $order) use ($s, &$counts) {
                if ($r->status !== StoreRefund::ASKED) {
                    return;
                }
                $counts['unanswered']++;
                $r->store_answer = 'none';
                $this->event($r, 'system', 'no_answer');
                if ($s['refund_no_answer'] === 'accept' && !in_array($order->status, StoreOrder::ACTIVE, true)) {
                    $this->grant($r, $order, $r->asked_amount, StoreRefund::BY_STORE, 0, 0);
                    DB::afterCommit(fn() => $this->tellStore($r, 'to_send'));
                    return;
                }
                $r->status = StoreRefund::TO_DECIDE;
                $r->save();
                $this->tellStaff($order, 'A store did not answer a refund: E-Ride decides');
                DB::afterCommit(fn() => $this->tellCustomer($r, 'looked_at'));
            });
        }));
        StoreRefund::where('status', StoreRefund::TO_SEND)->whereNull('late_told_at')->where('send_by', '<', now())->get()->each($this->alone(function (StoreRefund $refund) use (&$counts) {
            $this->onRefund($refund, function (StoreRefund $r, StoreOrder $order) use (&$counts) {
                if (!$r->isLate() || $r->late_told_at) {
                    return;
                }
                $counts['late']++;
                $r->fill(['late_told_at' => now()])->save();
                $this->event($r, 'system', 'late');
                $this->tellStaff($order, $r->sender === StoreRefund::BY_STORE ? 'A store did not send a refund in time' : 'Send money back to a food customer');
                if ($r->sender === StoreRefund::BY_STORE) {
                    DB::afterCommit(fn() => $this->tellStore($r, 'late'));
                }
            });
        }));
        StoreRefund::where('status', StoreRefund::SENT)->where('sent_at', '<', now()->subDays($s['refund_close_days']))->get()->each($this->alone(function (StoreRefund $refund) use (&$counts) {
            $this->onRefund($refund, function (StoreRefund $r) use (&$counts) {
                if ($r->status === StoreRefund::SENT) {
                    $counts['closed']++;
                    $r->fill(['status' => StoreRefund::DONE, 'closed_at' => now()])->save();
                    $this->event($r, 'system', 'closed');
                }
            });
        }));
        $this->markLateStores();
        return $counts;
    }

    /** Partners that did not send a refund in time are held (StoreMoney::heldFor) until they have. */
    public function markLateStores(?string $brandId = null): void
    {
        $late = StoreRefund::withoutGlobalScopes()->where('status', StoreRefund::TO_SEND)->where('sender', StoreRefund::BY_STORE)->where('send_by', '<', now())
            ->when($brandId, fn($q) => $q->where('brand_id', $brandId))->distinct()->pluck('brand_id');
        Store::whereIn('id', $late)->whereNull('refund_late_at')->update(['refund_late_at' => now()]);
        Store::whereNotNull('refund_late_at')->whereNotIn('id', $late)->when($brandId, fn($q) => $q->where('id', $brandId))->update(['refund_late_at' => null]);
    }

    // ------------------------------------------------------------ inside

    /**
     * Agreed: whoever holds the money must send it. The order, its parts and the store's account follow.
     * An order nobody has yet is stopped.
     */
    protected function grant(StoreRefund $r, StoreOrder $order, float $amount, string $bearer, float $credit, float $charge): void
    {
        $order->loadMissing('store', 'trip');
        if (in_array($order->status, [StoreOrder::ACCEPTED, StoreOrder::RIDER_REQUESTED], true) && $amount + 0.01 >= (float)$order->total) {
            app(StoreOrderServiceInterface::class)->stopForRefund($order);
        }
        $r->fill([
            'amount' => $amount, 'bearer' => $bearer, 'store_credit' => $credit, 'driver_charge' => $charge, 'status' => StoreRefund::TO_SEND,
            'sender' => $order->paid_to === StoreOrder::PAID_TO_SHOP ? StoreRefund::BY_STORE : StoreRefund::BY_ERIDE,
            'send_by' => now()->addHours(StoreSettings::all()['refund_send_hours']), 'driver_id' => $r->driver_id ?? $order->trip?->driver_id,
        ])->save();

        if ($credit > 0 && $order->paid_to === StoreOrder::PAID_TO_SHOP) {
            StoreAdjustment::create(['store_id' => $r->brand_id, 'store_order_id' => $order->id, 'store_refund_id' => $r->id, 'amount' => $credit,
                'reason' => $order->status === StoreOrder::CANCELLED ? 'no_rider_covered' : 'refund_covered', 'created_by' => $r->decided_by]);
        }
        if ((float)$order->eride_received > 0 && $order->paid_to === StoreOrder::PAID_TO_SHOP && $order->status === StoreOrder::CANCELLED && $amount + 0.01 >= (float)$order->total) {
            // The store sends back a delivery fee that E-Ride received.
            StoreAdjustment::create(['store_id' => $r->brand_id, 'store_order_id' => $order->id, 'store_refund_id' => $r->id, 'amount' => (float)$order->eride_received, 'reason' => 'refund_covered']);
        }
        $order->refunded_amount = StoreMoney::refundsOf($order)['refunded'];
        $order->refunded_at = now();
        if ($order->refunded_amount + 0.01 >= (float)$order->total) {
            $order->payment_status = StoreOrder::REFUNDED;
        }
        if ($order->settled_at) {
            StoreMoney::again($order, $r);
        } elseif ($order->status === StoreOrder::DELIVERY_FAILED) {
            $this->settleFailed($order);
        } elseif ($credit > 0 && $order->paid_to === StoreOrder::PAID_TO_ERIDE && in_array($order->status, StoreOrder::FINAL, true)) {
            $order->settled_at = now();
            StoreMoney::split($order);
        }
        $order->save();
        if ($charge > 0) {
            $this->chargeRider($order, $charge);
        }
        if ($order->payment_method === 'wallet' && $order->paid_to === StoreOrder::PAID_TO_ERIDE) {
            $this->toWallet($order, $amount);
            $r->fill(['status' => StoreRefund::DONE, 'sent_at' => now(), 'sent_ref' => 'wallet', 'received_at' => now(), 'closed_at' => now()])->save();
            $this->event($r, 'system', 'sent', null, $amount, translate('To the E-Ride account it was paid from.'));
        }
        DB::afterCommit(fn() => $this->tellCustomer($r, 'agreed'));
    }

    /** A failed delivery E-Ride has decided: its money is final, so it goes on the statement. */
    protected function settleFailed(StoreOrder $order): void
    {
        if ($order->status === StoreOrder::DELIVERY_FAILED && !$order->settled_at) {
            $order->settled_at = now();
            StoreMoney::split($order);
        }
    }

    protected function chargeRider(StoreOrder $order, float $charge): void
    {
        $trip = TripRequest::with('driver')->find($order->trip_request_id);
        if (!$trip?->driver) {
            return;
        }
        (new class {
            use TransactionTrait;
        })->parcelRefundDriverTransaction($trip, $charge);
        $driver = $trip->driver;
        DB::afterCommit(function () use ($driver, $order, $charge, $trip) {
            $this->push($driver, translate(key: 'Order #{ref}: {amount} to pay back', replace: ['ref' => $order->ref_id, 'amount' => getCurrencyFormat($charge)], locale: $driver->current_language_key),
                translate(key: 'The customer got money back because of the delivery. E-Ride added it to what you owe. Write to E-Ride support if you do not agree.', locale: $driver->current_language_key),
                'food_refund_charged', $trip->id, 'parcel');
        });
    }

    protected function toWallet(StoreOrder $order, float $amount): void
    {
        UserAccount::firstOrCreate(['user_id' => $order->customer_id]);
        $account = UserAccount::where('user_id', $order->customer_id)->lockForUpdate()->first();
        $account->wallet_balance += $amount;
        $account->save();
        Transaction::create(['attribute' => 'store_order_refund', 'attribute_id' => $order->id, 'credit' => $amount, 'balance' => $account->wallet_balance,
            'user_id' => $order->customer_id, 'account' => 'wallet_balance', 'trx_type' => 'Food & shop order refunded to customer wallet']);
    }

    protected function create(StoreOrder $order, string $source, string $status, float $amount, array $more = []): StoreRefund
    {
        $order->loadMissing('store', 'trip', 'customer');
        $customer = $order->customer;
        return StoreRefund::create($more + [
            'store_order_id' => $order->id, 'store_id' => $order->store_id, 'brand_id' => $order->store->parent_id ?: $order->store_id, 'customer_id' => $order->customer_id,
            'driver_id' => $order->trip?->driver_id, 'source' => $source, 'status' => $status, 'asked_amount' => $amount,
            'phone' => $customer?->phone ?: $order->receiver_phone, 'phone_name' => trim($customer?->first_name . ' ' . $customer?->last_name) ?: $order->receiver_name,
        ]);
    }

    protected function event(StoreRefund $r, string $who, string $event, ?string $userId = null, ?float $amount = null, ?string $words = null): void
    {
        StoreRefundEvent::create(['store_refund_id' => $r->id, 'who' => $who, 'user_id' => $userId, 'event' => $event, 'amount' => $amount, 'words' => $words ? Str::limit($words, 590, '') : null]);
    }

    /** Runs with the order's row locked. */
    protected function onOrder(StoreOrder $order, callable $fn): StoreRefund
    {
        return DB::transaction(fn() => $fn(StoreOrder::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail()));
    }

    /** Runs with the order, then the refund, locked. */
    protected function onRefund(StoreRefund $refund, callable $fn): StoreRefund
    {
        return DB::transaction(function () use ($refund, $fn) {
            $order = StoreOrder::withoutGlobalScopes()->whereKey($refund->store_order_id)->lockForUpdate()->firstOrFail();
            $r = StoreRefund::withoutGlobalScopes()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $fn($r, $order);
            return $r;
        });
    }

    private function alone(callable $fn): \Closure
    {
        return function ($refund) use ($fn) {
            try {
                $fn($refund);
            } catch (Throwable $e) {
                Log::error('Store refund tick: ' . $e->getMessage(), ['refund' => $refund->id]);
            }
        };
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    // ------------------------------------------------------------ messages

    protected function tellCustomer(StoreRefund $r, string $event): void
    {
        $order = $r->order()->withoutGlobalScopes()->first();
        $customer = $r->customer;
        if (!$order || !$customer?->fcm_token) {
            return;
        }
        $l = $customer->current_language_key;
        $amount = getCurrencyFormat($r->amount ?: $r->asked_amount);
        $by = $r->sender === StoreRefund::BY_STORE ? ($order->store?->displayName() ?? '') : 'E-Ride';
        [$title, $body] = match ($event) {
            'looked_at' => [translate(key: 'E-Ride is looking at your refund', locale: $l),
                translate(key: 'Order #{ref}: we look at what happened and answer you here.', replace: ['ref' => $order->ref_id], locale: $l)],
            'agreed' => $r->status === StoreRefund::DONE
                ? [translate(key: 'You get {amount} back', replace: ['amount' => $amount], locale: $l), translate(key: 'Order #{ref}: the money is back in your E-Ride account.', replace: ['ref' => $order->ref_id], locale: $l)]
                : [translate(key: 'You get {amount} back', replace: ['amount' => $amount], locale: $l),
                    translate(key: 'Order #{ref}: {by} sends it by Mobile Money to {phone}. You can change the number in the order.', replace: ['ref' => $order->ref_id, 'by' => $by, 'phone' => (string)$r->phone], locale: $l)],
            'refused' => [translate(key: 'Your refund was not accepted', locale: $l), $r->note ?: translate(key: 'Open the order to read why.', locale: $l)],
            'sent' => [translate(key: '{amount} was sent to you', replace: ['amount' => $amount], locale: $l),
                translate(key: '{by} sent it by Mobile Money to {phone}. Open the order and say if you have it.', replace: ['by' => $by, 'phone' => (string)$r->phone], locale: $l)],
            'checked' => [translate(key: 'E-Ride checked your refund', locale: $l), $r->note ?: ''],
            'send_again' => [translate(key: 'Your refund is sent again', locale: $l), translate(key: '{by} sends {amount} again to {phone}.', replace: ['by' => $by, 'amount' => $amount, 'phone' => (string)$r->phone], locale: $l)],
            default => [null, null],
        };
        if ($title) {
            $this->push($customer, $title, (string)$body, 'store_order_refund_' . $event, $order->trip_request_id, 'store_order', ['extra' => ['order_id' => $order->id, 'order_status' => $order->status]]);
        }
    }

    private function push(User $to, string $title, string $body, string $action, ?string $tripId, string $type, array $data = []): void
    {
        if (!$to->fcm_token) {
            return;
        }
        try {
            sendDeviceNotification(fcm_token: $to->fcm_token, title: $title, description: $body, status: 1, ride_request_id: $tripId, type: $type,
                notification_type: $type, action: $action, user_id: $to->id, notificationData: $data);
        } catch (Throwable $e) {
            Log::warning('Store refund push failed', ['user' => $to->id, 'error' => $e->getMessage()]);
        }
    }

    /** SMS to the kitchen's phone, when an SMS gateway is configured. The portal shows it anyway. */
    protected function tellStore(StoreRefund $r, string $event): void
    {
        $phone = $r->store?->phone;
        $ref = $r->order()->withoutGlobalScopes()->value('ref_id');
        if (!$phone) {
            return;
        }
        $with = ['ref' => $ref, 'amount' => getCurrencyFormat($r->amount ?: $r->asked_amount), 'url' => route('partner.refunds'), 'hours' => StoreSettings::all()['refund_answer_hours']];
        $message = match ($event) {
            'asked' => translate(key: 'E-Ride: a customer asks {amount} back for order #{ref}. Answer within {hours} hours: {url}', replace: $with),
            'late' => translate(key: 'E-Ride: {amount} for order #{ref} was not sent back in time. Send it now: {url}', replace: $with),
            'send_again' => translate(key: 'E-Ride: {amount} for order #{ref} did not reach the customer. Send it again: {url}', replace: $with),
            default => translate(key: 'E-Ride: send {amount} back to the customer of order #{ref}. Details: {url}', replace: $with),
        };
        try {
            (new class {
                use SmsGatewayForMessage;
            })::send($phone, $message);
        } catch (Throwable $e) {
            Log::info('Store refund SMS not sent', ['refund' => $r->id, 'error' => $e->getMessage()]);
        }
    }

    protected function tellStaff(StoreOrder $order, string $message): void
    {
        try {
            AdminNotification::create(['model' => 'store_order', 'model_id' => $order->id, 'message' => $message]);
        } catch (Throwable $e) {
            Log::info('Store refund admin notification not saved', ['order' => $order->id, 'error' => $e->getMessage()]);
        }
    }
}
