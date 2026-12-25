<?php

namespace Modules\StoreManagement\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\UserManagement\Entities\User;

/** One step of a refund: who did what, when, with their words. Never changed. */
class StoreRefundEvent extends Model
{
    public const UPDATED_AT = null;

    /** What each step says to staff and to the partner. */
    public const LABELS = [
        'asked' => 'Asked for the money back',
        'opened' => 'Opened by itself',
        'agreed' => 'Agreed to give it back',
        'refused' => 'Refused',
        'no_answer' => 'The store did not answer in time',
        'decided' => 'Decided: the money goes back',
        'decided_no' => 'Decided: no refund',
        'late' => 'Not sent in time',
        'sent' => 'Sent the money',
        'received' => 'Has the money',
        'not_received' => 'Says the money did not come',
        'confirmed' => 'Checked: the money was sent',
        'send_again' => 'Must be sent again',
        'taken_over' => 'E-Ride sends it instead of the store',
        'closed' => 'Closed: nobody said it did not come',
        'number' => 'Changed the number',
        'withdrawn' => 'Took the request back',
    ];

    protected $fillable = ['store_refund_id', 'who', 'user_id', 'event', 'amount', 'words'];

    protected $casts = ['amount' => 'float', 'created_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function label(): string
    {
        return translate(self::LABELS[$this->event] ?? $this->event);
    }
}
