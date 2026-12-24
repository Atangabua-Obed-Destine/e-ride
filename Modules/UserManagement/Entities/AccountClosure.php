<?php

namespace Modules\UserManagement\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One closing of an account: what was asked, when it is erased, what was done. */
class AccountClosure extends Model
{
    public const WAITING = 'waiting';
    public const HIDDEN = 'hidden';
    public const ERASED = 'erased';
    public const KEPT = 'kept';

    protected $guarded = ['id'];

    protected $casts = ['erase_on' => 'datetime', 'erased_at' => 'datetime', 'hid' => 'array', 'counts' => 'array'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
