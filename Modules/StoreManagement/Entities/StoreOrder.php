<?php

namespace Modules\StoreManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\User;

/**
 * A customer's prepaid order from a partner store. Moves only through
 * StoreOrderService. Delivery is the parcel trip in trip_request_id.
 *
 * Status values are mirrored by the customer app's AppConstants.
 */
class StoreOrder extends Model
{
    use HasUuid;

    // Sent, the restaurant confirms, suggests changes or declines (nothing paid yet).
    public const AWAITING_CONFIRMATION = 'awaiting_confirmation';
    // The restaurant suggested changes: the customer accepts (then pays) or cancels.
    public const CHANGES_PROPOSED = 'changes_proposed';
    // Confirmed (confirmed_at set): the customer pays by pay_by, then the kitchen starts.
    // Older orders without confirmed_at were paid before the store saw them.
    public const AWAITING_PAYMENT = 'awaiting_payment';
    // Older flow only: paid, waiting for the store to accept.
    public const PLACED = 'placed';
    public const ACCEPTED = 'accepted';
    public const RIDER_REQUESTED = 'rider_requested';
    public const PICKED_UP = 'picked_up';
    public const DELIVERED = 'delivered';
    public const REJECTED = 'rejected';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';
    public const DELIVERY_FAILED = 'delivery_failed';

    /** Partner still has to act or is cooking: shown on the portal board. */
    public const ACTIVE = [self::AWAITING_CONFIRMATION, self::CHANGES_PROPOSED, self::PLACED, self::ACCEPTED, self::RIDER_REQUESTED, self::PICKED_UP];
    /** Before payment: the restaurant and the customer are still agreeing on the order. */
    public const BEFORE_PAYMENT = [self::AWAITING_CONFIRMATION, self::CHANGES_PROPOSED, self::AWAITING_PAYMENT];
    public const FINAL = [self::DELIVERED, self::REJECTED, self::CANCELLED, self::EXPIRED, self::DELIVERY_FAILED];

    /** How the customer gets it. */
    public const DELIVERY = 'delivery';
    public const DINE_IN = 'dine_in';
    public const PICKUP = 'pickup';
    /** Room service: the hotel's restaurant staff carry it to the guest's room (no rider, no fee). */
    public const ROOM = 'room';
    public const WAYS = [self::DELIVERY, self::DINE_IN, self::PICKUP, self::ROOM];
    /** Ways had at the store, no address: eat there, collect, or (room service) at the hotel. */
    public const NO_ADDRESS = [self::DINE_IN, self::PICKUP, self::ROOM];

    /** Who brings a delivery: an E-Ride rider, or the store's own staff (close by). */
    public const BY_RIDER = 'rider';
    public const BY_STORE = 'store';

    public const UNPAID = 'unpaid';
    public const PAID = 'paid';
    public const REFUNDED = 'refunded';

    protected $fillable = [
        'customer_id', 'store_id', 'zone_id', 'status', 'fulfilment', 'arrive_at', 'guests', 'collect_code', 'ready_told_at', 'switch',
        'delivered_by', 'rider_fee', 'store_covers', 'own_delivery_share', 'out_at', 'riders_open',
        'delivery_payment_request_id', 'items_subtotal', 'delivery_fee', 'total',
        'payment_method', 'payment_status', 'payment_request_id', 'paid_at', 'refunded_amount', 'refunded_at',
        'drop_address', 'drop_latitude', 'drop_longitude', 'receiver_name', 'receiver_phone', 'note',
        'delivery_quote', 'quote_expires_at', 'prep_minutes', 'ready_at', 'trip_request_id', 'rider_attempts',
        'partner_earning', 'placed_at', 'accepted_at', 'rider_requested_at', 'picked_up_at', 'delivered_at',
        'cancelled_at', 'cancelled_by', 'cancel_reason', 'confirmed_at', 'pay_by', 'proposal', 'proposed_at',
        'reseller_id', 'reseller_pct', 'reseller_commission', 'reseller_payout_id',
        'paid_to', 'owed_to_eride', 'statement_id', 'shop_refund_due', 'shop_refund_sent_at', 'shop_refund_ref',
        'hotel_id', 'hotel_stay_id', 'room_label', 'pos_charged_to_room',
        'settled_at', 'pay_fee', 'commission_pct', 'commission', 'eride_received', 'driver_part', 'eride_part',
    ];

    /** Where the customer's money went: to E-Ride (paid out later) or the business's own Fapshi. */
    public const PAID_TO_ERIDE = 'eride';
    public const PAID_TO_SHOP = 'shop';
    /** Room service put on the guest's room bill in POS Innova: E-Ride holds and is owed nothing. */
    public const PAID_TO_ROOM_BILL = 'room_bill';
    public const ROOM_BILL = 'room_bill';

    protected $casts = [
        'ref_id' => 'integer',
        'arrive_at' => 'datetime',
        'guests' => 'integer',
        'ready_told_at' => 'datetime',
        'switch' => 'array',
        'items_subtotal' => 'float',
        'delivery_fee' => 'float',
        'rider_fee' => 'float',
        'store_covers' => 'float',
        'own_delivery_share' => 'float',
        'out_at' => 'datetime',
        'riders_open' => 'boolean',
        'total' => 'float',
        'refunded_amount' => 'float',
        'partner_earning' => 'float',
        'owed_to_eride' => 'float',
        'settled_at' => 'datetime',
        'pay_fee' => 'float',
        'commission_pct' => 'float',
        'commission' => 'float',
        'eride_received' => 'float',
        'driver_part' => 'float',
        'eride_part' => 'float',
        'shop_refund_due' => 'float',
        'shop_refund_sent_at' => 'datetime',
        'pos_rung_up_at' => 'datetime',
        'pos_cancel_seen_at' => 'datetime',
        'pos_lines' => 'array',
        'pos_matches' => 'boolean',
        'pos_sale_id' => 'integer',
        'pos_sale_total' => 'integer',
        'pos_charged_to_room' => 'boolean',
        'reseller_pct' => 'float',
        'reseller_commission' => 'float',
        'drop_latitude' => 'float',
        'drop_longitude' => 'float',
        'delivery_quote' => 'array',
        'prep_minutes' => 'integer',
        'rider_attempts' => 'integer',
        'quote_expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'refunded_at' => 'datetime',
        'ready_at' => 'datetime',
        'placed_at' => 'datetime',
        'accepted_at' => 'datetime',
        'rider_requested_at' => 'datetime',
        'picked_up_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'pay_by' => 'datetime',
        'proposal' => 'array',
        'proposed_at' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();
        static::creating(function (StoreOrder $order) {
            $order->ref_id = \App\Lib\NextNumber::take(\App\Lib\NextNumber::STORE_ORDERS, fn() => static::max('ref_id') ?? 1000);
        });
    }

    public function isRoom(): bool
    {
        return $this->fulfilment === self::ROOM;
    }

    public function onRoomBill(): bool
    {
        return $this->paid_to === self::PAID_TO_ROOM_BILL;
    }

    /** Delivered by a rider (the default), not eaten there or collected. */
    public function isDelivery(): bool
    {
        return ($this->fulfilment ?? self::DELIVERY) === self::DELIVERY;
    }

    /** Food sent to somebody else ("Ngwa"), who gets it at the door; null: the customer eats it. */
    public function forSomeone(): ?string
    {
        $digits = fn($p) => substr(preg_replace('/\D/', '', (string)$p), -9);
        return $this->isDelivery() && trim((string)$this->receiver_name) !== '' && $digits($this->receiver_phone) !== ''
            && $digits($this->receiver_phone) !== $digits($this->customer?->phone) ? trim($this->receiver_name) : null;
    }

    /** A delivery the store's own staff bring: no rider, a code at the door. */
    public function byStore(): bool
    {
        return $this->isDelivery() && $this->delivered_by === self::BY_STORE;
    }

    /**
     * What the rider's trip is worth. Normally what the customer paid for
     * delivery; the full rider fare when the store first chose to bring it
     * itself and then asked for a rider (it pays the difference).
     */
    public function riderFare(): float
    {
        return $this->store_covers > 0 ? (float)$this->rider_fee : (float)$this->delivery_fee;
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StoreOrderItem::class)->orderBy('id');
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(TripRequest::class, 'trip_request_id');
    }

    /** Money going back to the customer, newest first. */
    public function refunds(): HasMany
    {
        return $this->hasMany(StoreRefund::class)->latest()->orderByDesc('id');
    }

    public function review(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(StoreReview::class);
    }

    /** Delivered, not rated yet, and recent enough to still ask. */
    public function canBeReviewed(): bool
    {
        return $this->status === self::DELIVERED
            && $this->delivered_at?->gt(now()->subDays(StoreReview::MAX_DAYS_TO_REVIEW))
            && !$this->review()->exists();
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true) || $this->isConfirmedUnpaid();
    }

    /** Confirmed by the restaurant, waiting for the customer to pay. */
    public function isConfirmedUnpaid(): bool
    {
        return $this->status === self::AWAITING_PAYMENT && $this->confirmed_at !== null;
    }

    /** "2x Jollof rice, 1x Chapman" */
    public function itemsSummary(): string
    {
        return $this->items->map(fn(StoreOrderItem $i) => $i->quantity . 'x ' . $i->name)->implode(', ');
    }
}
