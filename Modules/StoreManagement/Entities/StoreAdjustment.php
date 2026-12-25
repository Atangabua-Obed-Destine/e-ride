<?php

namespace Modules\StoreManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\UserManagement\Entities\User;

/**
 * Money between E-Ride and a partner outside the orders of a statement. Plus: E-Ride owes the
 * partner (it comes off the next statement). Minus: the partner owes more (added to it).
 */
class StoreAdjustment extends Model
{
    use HasUuid;

    public const REASONS = [
        'refund_covered' => 'E-Ride pays for a refund the store sent',
        'no_rider_covered' => 'E-Ride pays for the food: no rider came',
        'rates_changed' => 'An order was refunded after its statement',
        'eride_sent_it' => 'E-Ride sent a refund instead of the store',
        'carried' => 'Carried over from the last statement',
        'manual' => 'Added by E-Ride',
    ];

    public const IN_STATEMENT = 'statement';
    public const IN_BALANCE = 'balance';

    protected $fillable = ['store_id', 'store_order_id', 'store_refund_id', 'amount', 'reason', 'note', 'settled_in', 'statement_id', 'created_by'];

    protected $casts = ['amount' => 'float'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class, 'store_id')->withTrashed();
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(StoreOrder::class, 'store_order_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function label(): string
    {
        return translate(self::REASONS[$this->reason] ?? $this->reason);
    }
}
