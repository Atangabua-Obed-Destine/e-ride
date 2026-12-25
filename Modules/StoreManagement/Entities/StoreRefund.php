<?php

namespace Modules\StoreManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\UserManagement\Entities\User;

/**
 * Money that goes back to a customer of Food & Shops. Moves only through StoreRefundService.
 *
 *   asked ──(partner agrees)──► to_send ──(reference)──► sent ──(customer has it, or days pass)──► done
 *     └──(refuses, or no answer)──► to_decide ──(E-Ride)──► to_send | refused
 *                                                 sent ──(customer: I did not get it)──► disputed ──(E-Ride)──► done | to_send
 */
class StoreRefund extends Model
{
    use HasUuid;

    // Status.
    public const ASKED = 'asked';         // the partner answers
    public const TO_DECIDE = 'to_decide'; // E-Ride decides
    public const TO_SEND = 'to_send';     // agreed: the money must be sent
    public const SENT = 'sent';           // sent, with its reference; the customer confirms
    public const DISPUTED = 'disputed';   // the customer says it did not come
    public const DONE = 'done';
    public const REFUSED = 'refused';
    public const WITHDRAWN = 'withdrawn'; // the customer took it back
    public const OPEN = [self::ASKED, self::TO_DECIDE, self::TO_SEND, self::SENT, self::DISPUTED];
    /** Agreed: counts as given back on the order. */
    public const AGREED = [self::TO_SEND, self::SENT, self::DISPUTED, self::DONE];

    public const LABELS = [
        self::ASKED => 'Waiting for the store', self::TO_DECIDE => 'E-Ride decides', self::TO_SEND => 'To send', self::SENT => 'Sent',
        self::DISPUTED => 'Did not arrive', self::DONE => 'Done', self::REFUSED => 'Refused', self::WITHDRAWN => 'Taken back',
    ];

    // Where it came from.
    public const CUSTOMER = 'customer';
    public const STORE_CANCELLED = 'store_cancelled';
    public const NO_RIDER = 'no_rider';
    public const DELIVERY_FAILED = 'delivery_failed';
    public const ERIDE_CANCELLED = 'eride_cancelled';
    public const CUSTOMER_CANCELLED = 'customer_cancelled';
    public const LATE_PAYMENT = 'late_payment';
    public const STAFF = 'staff';

    public const SOURCES = [
        self::CUSTOMER => 'The customer asked',
        self::STORE_CANCELLED => 'The store cancelled a paid order',
        self::NO_RIDER => 'No rider came and the store stopped the order',
        self::DELIVERY_FAILED => 'The delivery failed',
        self::ERIDE_CANCELLED => 'E-Ride cancelled the order',
        self::CUSTOMER_CANCELLED => 'The customer cancelled before the store started',
        self::LATE_PAYMENT => 'Paid after the order was closed, or twice',
        self::STAFF => 'Opened by E-Ride',
    ];

    // Who pays for it in the end.
    public const BY_STORE = 'store';
    public const BY_RIDER = 'rider';
    public const BY_ERIDE = 'eride';
    public const BEARERS = [self::BY_STORE => 'The store', self::BY_RIDER => 'The delivery rider', self::BY_ERIDE => 'E-Ride'];

    /** Why the customer asks. */
    public const REASONS = [
        'never_came' => 'My order never came',
        'too_late' => 'It came much too late',
        'damaged' => 'It was spilled or damaged on the way',
        'missing' => 'Something was missing',
        'wrong' => 'I got the wrong items',
        'bad' => 'It was not good (cold, spoiled, badly made)',
        'closed' => 'The place was closed when I came',
        'not_ready' => 'It was not ready when I came',
        'other' => 'Something else',
    ];
    /** About the way to the customer, not the food: E-Ride's own riders brought it, so E-Ride looks at it itself. */
    public const DELIVERY_REASONS = ['never_came', 'too_late', 'damaged'];

    protected $fillable = [
        'store_order_id', 'store_id', 'brand_id', 'customer_id', 'driver_id', 'store_payment_id', 'payment_reference', 'source', 'status',
        'reason', 'comment', 'photos', 'asked_items', 'asked_amount', 'amount', 'phone', 'phone_name', 'answer_by', 'store_answer', 'store_words',
        'store_offer', 'store_answered_at', 'store_answered_by', 'bearer', 'store_credit', 'driver_charge', 'note', 'decided_by', 'decided_at',
        'sender', 'send_by', 'late_told_at', 'sent_at', 'sent_ref', 'sent_by', 'received_at', 'not_received_at', 'not_received_words', 'closed_at',
    ];

    protected $casts = [
        'photos' => 'array', 'asked_items' => 'array', 'asked_amount' => 'float', 'amount' => 'float', 'store_offer' => 'float',
        'store_credit' => 'float', 'driver_charge' => 'float', 'answer_by' => 'datetime', 'store_answered_at' => 'datetime', 'decided_at' => 'datetime',
        'send_by' => 'datetime', 'late_told_at' => 'datetime', 'sent_at' => 'datetime', 'received_at' => 'datetime', 'not_received_at' => 'datetime', 'closed_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return in_array($this->status, self::OPEN, true);
    }

    /** A payment the order never used: not part of what the order cost. */
    public function outsideOrder(): bool
    {
        return $this->source === self::LATE_PAYMENT;
    }

    public function label(): string
    {
        return translate(self::LABELS[$this->status] ?? $this->status);
    }

    public function badge(): string
    {
        return match (true) {
            $this->isLate(), $this->status === self::DISPUTED => 'badge-danger',
            in_array($this->status, [self::ASKED, self::TO_DECIDE, self::TO_SEND], true) => 'badge-warning',
            $this->status === self::DONE, $this->status === self::SENT => 'badge-success',
            default => 'bg-secondary',
        };
    }

    public function isLate(): bool
    {
        return $this->status === self::TO_SEND && (bool)$this->send_by?->isPast();
    }

    /** What E-Ride's staff must do: decide, look into "I did not get it", or send what is E-Ride's to send. */
    public static function forStaff(): Builder
    {
        return self::query()->where(fn($q) => $q->whereIn('status', [self::TO_DECIDE, self::DISPUTED])
            ->orWhere(fn($w) => $w->where('status', self::TO_SEND)->where('sender', self::BY_ERIDE)));
    }

    /** What a partner must do. */
    public static function forStore(string $brandId, ?array $kitchens = null): Builder
    {
        return self::query()->where('brand_id', $brandId)->when($kitchens !== null, fn($q) => $q->whereIn('store_id', $kitchens))
            ->where(fn($q) => $q->where('status', self::ASKED)->orWhere(fn($w) => $w->where('status', self::TO_SEND)->where('sender', self::BY_STORE)));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class, 'store_order_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id')->withTrashed();
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'brand_id')->withTrashed();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id')->withTrashed();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id')->withTrashed();
    }

    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by')->withTrashed();
    }

    public function events(): HasMany
    {
        return $this->hasMany(StoreRefundEvent::class)->orderBy('id');
    }
}
