<?php

namespace Modules\ZoneManagement\Lib;

/**
 * "In my city" for a list. ?scope=here: only the person's city (and the towns served with it);
 * otherwise their city first and the rest after, as an app that does not know cities yet shows
 * it. ?city=ID looks at another city. The answer says which city, and what is elsewhere.
 */
class CityScope
{
    public function __construct(public readonly ?array $city, public readonly bool $only)
    {
    }

    public static function from($request, $lat = null, $lng = null): self
    {
        $city = Cities::get($request->input('city')) ?? Cities::forRequest($request, $lat, $lng);
        return new self($city, $request->input('scope') === 'here' && $city !== null);
    }

    /** @return int[] ids of the city and what is served with it */
    public function ids(): array
    {
        return Cities::together($this->city);
    }

    /** Narrows, or puts the city first. $column: e.g. market_shops.city_id. */
    public function apply($query, string $column)
    {
        $ids = $this->ids();
        if (!$ids) {
            return $query;
        }
        $list = implode(',', array_map('intval', $ids));
        return $this->only ? $query->whereIn($column, $ids) : $query->orderByRaw("CASE WHEN $column IN ($list) THEN 0 WHEN $column IS NULL THEN 1 ELSE 2 END");
    }

    /** What the app shows above the list. $elsewhere: how many there are in other cities (null: not counted). */
    public function answer(?int $elsewhere = null): array
    {
        return ['city' => RideArea::city($this->city), 'scope' => $this->only ? 'here' : 'all', 'elsewhere' => $elsewhere];
    }

    /** On one row: its city, and whether it is another one than the person's. */
    public function row(int|string|null $cityId): array
    {
        $its = Cities::get($cityId);
        return ['city_name' => Cities::label($its), 'other_city' => $its !== null && $this->city !== null && $its['area_id'] !== $this->city['area_id']];
    }
}
