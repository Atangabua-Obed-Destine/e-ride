<?php

namespace Modules\BusManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\ZoneManagement\Traits\InCity;
use Modules\ZoneManagement\Lib\Cities;
/** A city an agency goes to from its own city, with its drop-off points. */
class BusDestination extends Model
{
    use HasUuid, InCity;

    protected array $cityPoint = [];
    protected ?string $cityText = 'city';
    protected bool $cityTextFirst = true;

    protected $fillable = ['agency_id', 'city', 'duration_minutes', 'active', 'sort'];

    protected $casts = ['active' => 'boolean', 'duration_minutes' => 'integer'];

    public function agency(): BelongsTo
    {
        return $this->belongsTo(BusAgency::class, 'agency_id');
    }

    public function dropPoints(): HasMany
    {
        return $this->hasMany(BusDropPoint::class, 'destination_id')->orderBy('sort');
    }

    /** Going to this city, however it is written. */
    public function scopeGoesTo($q, ?string $city)
    {
        $known = Cities::find($city);
        return $known ? $q->where('bus_destinations.city_id', $known['id']) : $q->where('bus_destinations.city', (string)$city);
    }

    protected static function booted(): void
    {
        static::saving(function (self $d) {
            if ($d->isDirty('city') && ($known = Cities::exact($d->city))) {
                $d->city = $known['name'];
            }
        });
    }
}
