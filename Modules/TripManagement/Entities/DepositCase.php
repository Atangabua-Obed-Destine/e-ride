<?php

namespace Modules\TripManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\UserManagement\Entities\User;

/**
 * A deposit paid for a ride that did not take place, held until E-Ride decides (DepositCases).
 * Trip management > Booking deposits > To decide.
 */
class DepositCase extends Model
{
    use HasUuid;

    public const OPEN = 'open';
    public const DECIDED = 'decided';

    public const CUSTOMER_CANCELLED = 'customer_cancelled';
    public const DRIVER_CANCELLED = 'driver_cancelled';
    public const NO_DRIVER = 'no_driver';
    public const ERIDE_CANCELLED = 'eride_cancelled';
    public const NO_AGREEMENT = 'no_agreement';
    public const LATE_PAYMENT = 'late_payment';

    /** What happened, for staff. */
    public const SITUATIONS = [
        self::CUSTOMER_CANCELLED => 'The customer cancelled',
        self::DRIVER_CANCELLED => 'The driver cancelled',
        self::NO_DRIVER => 'No driver was found',
        self::ERIDE_CANCELLED => 'E-Ride cancelled the trip',
        self::NO_AGREEMENT => 'No agreement on the price of the move',
        self::LATE_PAYMENT => 'Paid after the trip was closed, or twice',
    ];

    /** What the system knows that speaks for the customer. */
    public const HINTS = [
        'driver_late' => 'The driver was late',
        'area_paused' => 'The area was paused for safety',
        'identity_mismatch' => 'The customer said another driver or vehicle came',
        'no_driver_yet' => 'No driver had the ride at that moment',
        'before_pickup' => 'Cancelled in good time before the pickup',
        'free_window' => 'Cancelled right after paying',
    ];

    /** Why the customer asks for it. */
    public const REASONS = [
        'no_ride' => 'I paid and got no ride',
        'driver_did_not_come' => 'The driver did not come',
        'driver_late' => 'The driver was too late',
        'asked_me_to_cancel' => 'The driver asked me to cancel',
        'asked_for_more_money' => 'The driver asked for more money',
        'wrong_driver_or_vehicle' => 'Another driver or vehicle came',
        'unsafe' => 'I did not feel safe',
        'mistake' => 'I booked or paid by mistake',
        'other' => 'Something else',
    ];

    protected $fillable = [
        'trip_request_id', 'deposit_id', 'payment_request_id', 'customer_id', 'driver_id', 'amount', 'situation', 'hint', 'facts', 'status',
        'asked_at', 'reason', 'comment', 'phone', 'to_customer', 'to_driver', 'to_eride', 'note', 'decided_by', 'decided_at',
    ];

    protected $casts = [
        'amount' => 'float', 'to_customer' => 'float', 'to_driver' => 'float', 'to_eride' => 'float',
        'facts' => 'array', 'asked_at' => 'datetime', 'decided_at' => 'datetime',
    ];

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }

    /** The reasons that make sense for what happened. @return string[] */
    public function reasonKeys(): array
    {
        if ($this->situation === self::CUSTOMER_CANCELLED && $this->hint === 'no_driver_yet') {
            return ['no_ride', 'asked_me_to_cancel', 'asked_for_more_money', 'other'];
        }
        return match ($this->situation) {
            self::CUSTOMER_CANCELLED => ['driver_did_not_come', 'driver_late', 'asked_me_to_cancel', 'asked_for_more_money', 'wrong_driver_or_vehicle', 'unsafe', 'mistake', 'other'],
            self::NO_AGREEMENT => ['asked_for_more_money', 'driver_did_not_come', 'wrong_driver_or_vehicle', 'other'],
            self::LATE_PAYMENT => ['no_ride', 'mistake', 'other'],
            default => ['no_ride', 'other'],
        };
    }

    public function deposit(): BelongsTo
    {
        return $this->belongsTo(TripDeposit::class, 'deposit_id');
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(TripRequest::class, 'trip_request_id')->withTrashed();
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
}
