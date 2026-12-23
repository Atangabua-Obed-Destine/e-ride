<?php

namespace Modules\UserManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class UserAccount extends Model
{
    use HasFactory, HasUuid;

    protected $fillable = [
        'user_id',
        'payable_balance',
        'receivable_balance',
        'received_balance',
        'pending_balance',
        'wallet_balance',
        'total_withdrawn',
        'referral_earn',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'payable_balance' => 'float',
        'receivable_balance' => 'float',
        'received_balance' => 'float',
        'pending_balance' => 'float',
        'wallet_balance' => 'float',
        'total_withdrawn' => 'float',
        'referral_earn' => 'float',
    ];

    private const BALANCES = ['payable_balance', 'receivable_balance', 'received_balance', 'pending_balance', 'wallet_balance', 'total_withdrawn', 'referral_earn'];

    /**
     * Balances are saved as "+500", not as "is now 12 500". The code reads an account, adds to it
     * and saves: two payments at the same moment (every trip touches E-Ride's one account) read the
     * same figure, and the second save used to wipe out the first. Adding in the database keeps both.
     */
    protected function performUpdate(Builder $query)
    {
        $moved = [];
        foreach (self::BALANCES as $column) {
            if ($this->isDirty($column) && array_key_exists($column, $this->original)) {
                $moved[$column] = round((float)$this->attributes[$column] - (float)$this->original[$column], 2);
            }
        }
        if (!$moved) {
            return parent::performUpdate($query);
        }
        if ($this->fireModelEvent('updating') === false) {
            return false;
        }
        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }
        $dirty = $this->getDirtyForUpdate();
        foreach ($moved as $column => $by) {
            $dirty[$column] = DB::raw('`' . $column . '` ' . ($by < 0 ? '- ' : '+ ') . number_format(abs($by), 2, '.', ''));
        }
        $this->setKeysForSaveQuery($query)->update($dirty);
        $this->syncChanges();
        $this->fireModelEvent('updated', false);
        return true;
    }

    protected static function newFactory()
    {
        return \Modules\UserManagement\Database\factories\UserAccountFactory::new();
    }

    public function user(){
        return $this->belongsTo(User::class, 'user_id','id');
    }

    public function scopeAdminAccount($query)
    {
        return $query->where('user_id', User::query()->firstWhere('user_type', 'super-admin')->id);
    }
}
