<?php

namespace Modules\TransactionManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One month of the technology partner's share of E-Ride's earnings. */
class RevenueShareStatement extends Model
{
    use HasUuid;

    public const DRAFT = 'draft';
    public const ISSUED = 'issued';
    public const PAID = 'paid';

    protected $fillable = [
        'month', 'status', 'rates', 'base_total', 'partner_total', 'eride_total', 'held_total', 'payable', 'lines_count',
        'issued_at', 'flag_until', 'due_on', 'paid_at', 'paid_amount', 'paid_reference', 'paid_by',
    ];

    protected $casts = [
        'month' => 'date',
        'rates' => 'array',
        'base_total' => 'float',
        'partner_total' => 'float',
        'eride_total' => 'float',
        'held_total' => 'float',
        'payable' => 'float',
        'paid_amount' => 'float',
        'issued_at' => 'datetime',
        'flag_until' => 'date',
        'due_on' => 'date',
        'paid_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(RevenueShareLine::class, 'statement_id');
    }

    /** "December 2026" */
    public function label(): string
    {
        return $this->month->translatedFormat('F Y');
    }

    /** E-Ride may still flag lines (until the end of the flag day). */
    public function flagWindowOpen(): bool
    {
        return $this->status === self::ISSUED && $this->flag_until !== null && now()->lte($this->flag_until->copy()->endOfDay());
    }

    public function isLate(): bool
    {
        return $this->status === self::ISSUED && $this->due_on !== null && now()->gt($this->due_on->copy()->endOfDay());
    }
}
