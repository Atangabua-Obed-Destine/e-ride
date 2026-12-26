<?php

namespace Modules\MarketManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\UserManagement\Entities\User;

/**
 * An order request from a buyer to one shop. The seller confirms each line or declines;
 * when something changed the buyer agrees; once confirmed the stock is held, the buyer
 * pays the seller directly (E-Ride never holds the money) and gives the receive code,
 * which completes the order.
 */
class MarketOrder extends Model
{
    use HasUuid;

    public const REQUESTED = 'requested';
    public const CHANGES = 'changes';
    public const CONFIRMED = 'confirmed';
    public const READY = 'ready';
    public const ON_THE_WAY = 'on_the_way';
    public const COMPLETED = 'completed';
    public const DECLINED = 'declined';
    public const EXPIRED = 'expired';
    public const CANCELLED = 'cancelled';

    /** Waiting on someone. */
    public const OPEN = [self::REQUESTED, self::CHANGES, self::CONFIRMED, self::READY, self::ON_THE_WAY];
    /** The seller has kept the stock. */
    public const HELD = [self::CONFIRMED, self::READY, self::ON_THE_WAY];
    public const FINAL = [self::COMPLETED, self::DECLINED, self::EXPIRED, self::CANCELLED];

    public const FULFILMENT = ['pickup', 'eride', 'seller'];
    /** Sent to a buyer in another city (Lib\OtherCities); not one of the shop's ways inside its city. */
    public const SEND = 'send';
    public const PAY_METHODS = ['cash_delivery', 'momo_delivery', 'pickup', 'before'];
    public const DECLINE_REASONS = ['sold_out', 'no_delivery_area', 'price_changed', 'closed_today', 'other'];

    protected $fillable = [
        'code', 'shop_id', 'buyer_id', 'seller_id', 'conversation_id', 'auction_id', 'payment_due_at', 'payment_arranged_at', 'status', 'fulfilment', 'pay_method', 'drop_lat', 'drop_lng',
        'drop_address', 'note', 'requested_total', 'confirmed_total', 'receive_code', 'decline_reason', 'decline_note', 'cancel_reason',
        'cancelled_by', 'trip_id', 'respond_by', 'agree_by', 'answered_at', 'confirmed_at', 'ready_at', 'completed_at', 'closed_at', 'stock_held',
        'send_city_id', 'send_way', 'send_agency', 'send_fee', 'send_collect', 'send_days', 'parcel_ref', 'sent_at', 'arrive_by', 'arrival_asked_at',
        'missing_at', 'missing_note',
    ];

    protected $casts = [
        'drop_lat' => 'float',
        'drop_lng' => 'float',
        'requested_total' => 'float',
        'confirmed_total' => 'float',
        'respond_by' => 'datetime',
        'payment_due_at' => 'datetime',
        'payment_arranged_at' => 'datetime',
        'agree_by' => 'datetime',
        'answered_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'ready_at' => 'datetime',
        'completed_at' => 'datetime',
        'closed_at' => 'datetime',
        'stock_held' => 'boolean',
        'send_city_id' => 'integer',
        'send_fee' => 'float',
        'send_collect' => 'boolean',
        'send_days' => 'integer',
        'sent_at' => 'datetime',
        'arrive_by' => 'datetime',
        'arrival_asked_at' => 'datetime',
        'missing_at' => 'datetime',
    ];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(MarketShop::class, 'shop_id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    public function lines(): HasMany
    {
        return $this->hasMany(MarketOrderLine::class, 'order_id')->orderBy('id');
    }

    public function review(): HasOne
    {
        return $this->hasOne(MarketReview::class, 'order_id');
    }

    public function roleOf(string $userId): ?string
    {
        return $userId === $this->buyer_id ? 'buyer' : ($userId === $this->seller_id ? 'seller' : null);
    }

    public function isSent(): bool
    {
        return $this->fulfilment === self::SEND;
    }

    /** What the buyer pays the shop: the items, and the sending when the shop takes it (not the agency's counter). */
    public function payable(): float
    {
        return round((float)($this->confirmed_total ?? $this->requested_total) + ($this->isSent() && !$this->send_collect ? (float)$this->send_fee : 0), 2);
    }

    /**
     * The buyer can say it did not arrive: from the day it should have, or, for an order paid
     * before sending, two days after the promised days when the shop never said it sent it.
     */
    public function canSayMissing(): bool
    {
        if (!$this->isSent() || $this->missing_at || !in_array($this->status, self::HELD, true)) {
            return false;
        }
        return $this->arrive_by ? $this->arrive_by->isPast()
            : (bool)$this->confirmed_at?->copy()->addDays((int)$this->send_days + 2)->isPast();
    }

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }
}
