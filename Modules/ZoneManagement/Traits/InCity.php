<?php

namespace Modules\ZoneManagement\Traits;

use Illuminate\Database\Eloquent\Builder;
use Modules\ZoneManagement\Lib\Cities;

/**
 * For anything that stands somewhere: its city (and its ride area, where the table has one) are
 * worked out from its position each time that changes, never typed. Say where the position is:
 *   protected array $cityPoint = ['latitude', 'longitude'];   // the default
 *   protected ?string $cityText = 'city';                     // a written city, when there is no position
 * cities:retag does the same for every row when an area or a city changes.
 */
trait InCity
{
    public static function bootInCity(): void
    {
        static::saving(function ($model) {
            [$lat, $lng] = $model->cityPointColumns();
            $text = $model->cityTextColumn();
            if (!$model->exists || $model->isDirty(array_filter([$lat, $lng, $text])) || $model->city_id === null) {
                $model->placeInCity();
            }
        });
    }

    /** Works out the city (and ride area) from the position, else from the written city. */
    public function placeInCity(): static
    {
        [$lat, $lng] = $this->cityPointColumns();
        $text = $this->cityTextColumn();
        $byPoint = $lat ? Cities::at($this->getAttribute($lat), $this->getAttribute($lng)) : null;
        $byText = $text ? Cities::find($this->getAttribute($text)) : null;
        $city = ($this->cityTextFirst ?? false) ? ($byText ?? $byPoint) : ($byPoint ?? $byText);
        // Nothing says where it is: where its owner was last seen (a private seller with no pin).
        if (!$city && method_exists($this, 'cityOwnerId') && ($owner = $this->cityOwnerId())) {
            $city = Cities::get(\Illuminate\Support\Facades\DB::table('users')->where('id', $owner)->value('city_id'));
        }
        if ($city || $this->city_id !== null) {
            $this->city_id = $city['id'] ?? null;
        }
        return $this;
    }

    /** Only what is in this city (and the towns served with it). No city: everything. */
    public function scopeInCity(Builder $query, ?array $city): Builder
    {
        return $city ? $query->whereIn($this->qualifyColumn('city_id'), Cities::together($city)) : $query;
    }

    /** This city first, the rest after. */
    public function scopeCityFirst(Builder $query, ?array $city): Builder
    {
        $ids = Cities::together($city);
        return $ids ? $query->orderByRaw('CASE WHEN ' . $this->qualifyColumn('city_id') . ' IN (' . implode(',', array_map('intval', $ids)) . ') THEN 0 ELSE 1 END') : $query;
    }

    /** @return array{0:?string,1:?string} */
    public function cityPointColumns(): array
    {
        return property_exists($this, 'cityPoint') ? ($this->cityPoint ?: [null, null]) : ['latitude', 'longitude'];
    }

    public function cityTextColumn(): ?string
    {
        return property_exists($this, 'cityText') ? $this->cityText : null;
    }
}
