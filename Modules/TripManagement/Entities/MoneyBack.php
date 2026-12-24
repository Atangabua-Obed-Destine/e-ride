<?php

namespace Modules\TripManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\UserManagement\Entities\User;

/**
 * Money E-Ride owes a customer on Mobile Money: a paid deposit when no ride took place, or a
 * payment that came too late. Somebody at E-Ride sends it and writes the reference (until Fapshi
 * payouts are switched on for E-Ride). Trip management > Booking deposits > To send back.
 */
class MoneyBack extends Model
{
    use HasUuid;

    public const PENDING = 'pending';
    public const SENT = 'sent';

    protected $fillable = ['trip_request_id', 'deposit_id', 'customer_id', 'payment_request_id', 'amount', 'phone', 'name', 'why', 'status', 'reference', 'sent_by', 'sent_at'];

    protected $casts = ['amount' => 'float', 'sent_at' => 'datetime'];

    public function trip(): BelongsTo
    {
        return $this->belongsTo(TripRequest::class, 'trip_request_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id')->withTrashed();
    }

    public function sentBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by')->withTrashed();
    }
}
