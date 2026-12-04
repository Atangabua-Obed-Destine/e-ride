<?php

namespace Modules\TransactionManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One earning on a revenue share statement: what E-Ride earned, the partner's % and amount. */
class RevenueShareLine extends Model
{
    use HasUuid;

    public const FLAG_OPEN = 'open';
    /** E-Ride was right: the line comes off the statement. */
    public const FLAG_UPHELD = 'upheld';
    /** The line was right after all: it counts (on a later statement if this one was already paid). */
    public const FLAG_DISMISSED = 'dismissed';

    protected $fillable = [
        'statement_id', 'earned_at', 'service', 'kind', 'source_type', 'source_id', 'reference', 'payment_ref', 'method',
        'base', 'share_percent', 'partner_amount', 'eride_amount',
        'flag', 'flag_note', 'flagged_by', 'flagged_at', 'answer', 'answered_by', 'answered_at', 'carried_to', 'note',
    ];

    protected $casts = [
        'earned_at' => 'datetime',
        'flagged_at' => 'datetime',
        'answered_at' => 'datetime',
        'base' => 'float',
        'share_percent' => 'float',
        'partner_amount' => 'float',
        'eride_amount' => 'float',
    ];

    public function statement(): BelongsTo
    {
        return $this->belongsTo(RevenueShareStatement::class, 'statement_id');
    }

    /** Counts toward the amount paid with this statement. */
    public function payable(): bool
    {
        return $this->flag === null || $this->flag === self::FLAG_DISMISSED;
    }
}
