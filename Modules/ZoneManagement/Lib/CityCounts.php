<?php

namespace Modules\ZoneManagement\Lib;

use Illuminate\Support\Collection;
use Modules\MarketManagement\Entities\JobEmployer;
use Modules\MarketManagement\Entities\JobPost;
use Modules\PlaceManagement\Entities\Listing;
use Modules\PlaceManagement\Entities\Place;
use Modules\PlaceManagement\Entities\PlaceCategory;
use Modules\StoreManagement\Entities\Store;
use Throwable;

/** The list of cities to look at, for one service: how much there is in each, one's own first. */
class CityCounts
{
    /** The towns most people look for: before the small ones when there is as much (or nothing yet) in each. */
    private const BIG = ['douala', 'yaounde', 'bamenda', 'bafoussam', 'buea', 'garoua', 'maroua', 'ngaoundere', 'kumba', 'kribi', 'dschang', 'bertoua', 'ebolowa', 'edea', 'nkongsamba'];

    /** Is there anything of it in another city than this one? */
    public static function elsewhere(string $what, ?array $home, bool $tester = false): bool
    {
        return collect(self::picker($what, $home, $tester))->contains(fn($c) => !$c['mine'] && $c['items'] > 0);
    }

    /** @return array<int, array{id:int,name:string,region:string,with:string[],items:int,mine:bool,open:bool}> */
    public static function picker(string $what, ?array $home, bool $tester = false): array
    {
        try {
            $counts = self::of($what);
        } catch (Throwable $e) {
            // The numbers are a help: without them the cities can still be chosen.
            report($e);
            $counts = collect();
        }
        $sum = [];
        foreach ($counts as $id => $n) {
            if ($area = Cities::area(Cities::get($id))) {
                $sum[$area['id']] = ($sum[$area['id']] ?? 0) + (int)$n;
            }
        }
        $mine = $home['area_id'] ?? null;
        $big = array_flip(self::BIG);
        $rank = fn($c) => $big[\Illuminate\Support\Str::slug(\Illuminate\Support\Str::ascii($c['name']))] ?? 99;
        return collect(Cities::all())
            // Towns served together are one line ("Buea", with Limbe and Tiko).
            ->filter(fn($c) => $c['area_id'] === $c['id'] && CitySettings::on($what, $c, $tester))
            ->map(fn($c) => [
                'id' => $c['id'], 'name' => Cities::label($c), 'region' => $c['region'],
                'latitude' => $c['lat'], 'longitude' => $c['lng'],
                'with' => array_values(array_map(fn($id) => Cities::label(Cities::get($id)), array_diff(Cities::together($c), [$c['id']]))),
                'items' => $sum[$c['id']] ?? 0, 'mine' => $c['id'] === $mine,
            ])
            // Food only where a shop delivers: an empty city is no choice there.
            ->when($what === 'food', fn($l) => $l->filter(fn($c) => $c['items'] > 0))
            ->sort(fn($a, $b) => [$b['mine'], $b['items'], $rank($a), $a['name']] <=> [$a['mine'], $a['items'], $rank($b), $b['name']])->values()->all();
    }

    /** What is there now, by city id. */
    private static function of(string $what): Collection
    {
        $query = match ($what) {
            'homes' => Listing::query()->where('status', Listing::LIVE)->where('units_available', '>', 0),
            'jobs' => JobPost::query()->where('status', JobPost::LIVE)->where(fn($q) => $q->whereNull('closes_at')->orWhere('closes_at', '>', now()))
                ->whereHas('employer', fn($q) => $q->where('status', '!=', JobEmployer::FROZEN)),
            'food' => Store::query()->where('is_active', 1),
            default => Place::query()->where('is_active', 1)->whereIn('explore_category', PlaceCategory::where('is_active', 1)->pluck('key')),
        };
        return $query->whereNotNull('city_id')->selectRaw('city_id, COUNT(*) as n')->groupBy('city_id')->pluck('n', 'city_id');
    }
}
