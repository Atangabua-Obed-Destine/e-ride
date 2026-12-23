<?php

namespace Modules\ZoneManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;
use Modules\AdminModule\Entities\ActivityLog;
use Modules\FareManagement\Entities\TripFare;
use Modules\FareManagement\Entities\ZoneWiseDefaultTripFare;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\UserLastLocation;

class Zone extends Model
{
    use HasFactory, SoftDeletes, HasUuid, HasSpatial;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'readable_id',
        'coordinates',
        'is_active',
        'extra_fare_status',
        'extra_fare_fee',
        'extra_fare_reason',
        'deleted_at',
        'created_at',
        'updated_at',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'readable_id'=> 'integer',
        'is_active' => 'boolean',
        'extra_fare_status' => 'boolean',
        'coordinates' => Polygon::class
    ];

    /**
     * The attributes that should be mutated to dates.
     *
     * @var array
     */
    protected $dates = ['deleted_at', 'created_at', 'updated_at'];


    public function tripFares()
    {
        return $this->hasMany(TripFare::class, 'zone_id');
    }

    public function defaultFare(): HasOne
    {
        return $this->hasOne(ZoneWiseDefaultTripFare::class, 'zone_id');
    }

    public function tripRequest()
    {
        return $this->hasMany(TripRequest::class, 'zone_id');
    }

    public function logs()
    {
        return $this->morphMany(ActivityLog::class, 'logable');
    }

    protected function scopeOfStatus($query, $status = 1)
    {
        $query->where('is_active', $status);
    }

    public function customers()
    {
        return $this->hasMany(UserLastLocation::class, 'zone_id')->where('type', CUSTOMER);
    }

    public function drivers()
    {
        return $this->hasMany(UserLastLocation::class, 'zone_id')->where('type', DRIVER);
    }

    protected static function newFactory()
    {
        return \Modules\ZoneManagement\Database\factories\ZoneFactory::new();
    }

    public function zoneTripFares()
    {
        return $this->hasMany(TripFare::class, 'zone_id');
    }

    public static function query(): Builder
    {
        return parent::query();
    }

    protected static function boot()
    {
        parent::boot();

        // Who drew, changed, switched or removed an area, and what it was before.
        static::updated(fn(Zone $zone) => $zone->writeLog(array_diff(array_keys($zone->getChanges()), ['updated_at', 'readable_id'])));
        static::deleted(fn(Zone $zone) => $zone->writeLog(['name', 'is_active']));
    }

    private function writeLog(array $fields): void
    {
        if (!$fields) {
            return;
        }
        $show = fn($value) => $value instanceof Polygon ? json_decode($value->toJson(), true) : $value;
        $log = new ActivityLog();
        $log->edited_by = (string)(auth()->id() ?? 'system');
        $log->before = collect($fields)->mapWithKeys(fn($f) => [$f => $f === 'coordinates' ? 'the border as it was' : $show($this->getOriginal($f))])->all();
        $log->after = $this->trashed() ? null : collect($fields)->mapWithKeys(fn($f) => [$f => $show($this->getAttribute($f))])->all();
        $this->logs()->save($log);
    }
}
