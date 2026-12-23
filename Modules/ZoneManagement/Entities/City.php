<?php

namespace Modules\ZoneManagement\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\ZoneManagement\Lib\Cities;

/** A city of Cameroon, open or not yet. Read it through Lib\Cities (cached); this model is for changes. */
class City extends Model
{
    public const LISTED = 'listed';        // known, nothing prepared
    public const PREPARING = 'preparing';  // being set up; only testers see it as open
    public const SOON = 'soon';            // announced, the waiting list is open
    public const OPEN = 'open';
    public const PAUSED = 'paused';        // no new bookings; trips under way finish
    public const STATUSES = [self::LISTED, self::PREPARING, self::SOON, self::OPEN, self::PAUSED];

    protected $guarded = ['id'];

    protected $casts = [
        'aliases' => 'array', 'services' => 'array', 'settings' => 'array', 'driver_papers' => 'array', 'checklist' => 'array',
        'latitude' => 'float', 'longitude' => 'float', 'reach_km' => 'float', 'route_factor' => 'float', 'speed_kmh' => 'float',
        'opened_at' => 'datetime', 'learned_at' => 'datetime', 'parent_id' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(fn() => Cities::forget());
        static::deleted(fn() => Cities::forget());
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function parts(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'zone_id');
    }
}
