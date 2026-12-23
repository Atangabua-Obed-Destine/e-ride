<?php

namespace Modules\ZoneManagement\Lib;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Entities\Zone;

/**
 * Which city a point, a word or a request is in. Everything city-specific asks here.
 * Cities and ride areas are few, so both are kept in the cache and points are matched in PHP:
 * a driver's position every 10 seconds costs no geometry query.
 *
 * A city is a plain array: id, area_id (itself, or the city it is served with), name, name_fr,
 * slug, words, region, lat, lng, reach_km, zone_id, status, services, settings, papers, factor, speed.
 * Status, area, services and settings of a part (Limbe) are those of its city (Buea).
 *
 * No cities yet (a new installation): everything answers null and works as before.
 */
class Cities
{
    private const CACHE = 'eride_cities_v1';
    private const ZONES = 'eride_ride_areas_v1';

    /** @var array<int, array>|null this request's copy */
    private static ?array $cities = null;
    private static ?array $areas = null;

    /** @return array<int, array> by id */
    public static function all(): array
    {
        return self::$cities ??= Cache::remember(self::CACHE, 600, fn() => self::load());
    }

    public static function forget(): void
    {
        self::$cities = self::$areas = null;
        Cache::forget(self::CACHE);
        Cache::forget(self::ZONES);
    }

    public static function get(int|string|null $id): ?array
    {
        return $id ? (self::all()[(int)$id] ?? null) : null;
    }

    /** The city that answers for this one: itself, or the city it is served with. */
    public static function area(?array $city): ?array
    {
        return $city ? (self::get($city['area_id']) ?? $city) : null;
    }

    /** Every city id served together with this one: what "in my city" means in a list. @return int[] */
    public static function together(?array $city): array
    {
        return $city ? array_values(array_map(fn($c) => $c['id'], array_filter(self::all(), fn($c) => $c['area_id'] === $city['area_id']))) : [];
    }

    /** The city at a point: by its ride area first, else the nearest centre within reach. Null: open country. */
    public static function at(float|string|null $lat, float|string|null $lng): ?array
    {
        if (!self::point($lat, $lng) || !self::all()) {
            return null;
        }
        [$lat, $lng] = [(float)$lat, (float)$lng];
        $zone = self::zoneAt($lat, $lng, false);
        if ($zone) {
            $here = array_filter(self::all(), fn($c) => $c['zone_id'] === $zone['id']);
            if ($here) {
                return self::nearest($here, $lat, $lng);
            }
        }
        return self::nearest(array_filter(self::all(), fn($c) => self::km($c['lat'], $c['lng'], $lat, $lng) <= $c['reach_km']), $lat, $lng);
    }

    /** The nearest cities to a point, whatever the distance ("the closest city where E-Ride is open"). */
    public static function near(float $lat, float $lng, ?callable $only = null, int $limit = 1): array
    {
        $list = array_filter(self::all(), $only ?? fn() => true);
        usort($list, fn($a, $b) => self::km($a['lat'], $a['lng'], $lat, $lng) <=> self::km($b['lat'], $b['lng'], $lat, $lng));
        return array_slice($list, 0, $limit);
    }

    /** The city somebody wrote: "yde", "Yaounde", "Douala Bonabéri", "Buéa". Whole words only. */
    public static function find(?string $text): ?array
    {
        $t = self::plain($text);
        if ($t === '') {
            return null;
        }
        $best = null;
        $length = 0;
        foreach (self::all() as $city) {
            foreach ($city['words'] as $word) {
                // The longest name wins ("nanga eboko" before "eboko"); then the one written first.
                if (strlen($word) > $length && preg_match('/(^| )' . preg_quote($word, '/') . '( |$)/', $t)) {
                    $best = $city;
                    $length = strlen($word);
                }
            }
        }
        // "Douala Bali", "Bamenda, Bali": the first city written is the city, the rest is a neighbourhood.
        if ($best) {
            foreach (self::all() as $city) {
                foreach ($city['words'] as $word) {
                    if (str_starts_with($t, $word . ' ') || $t === $word) {
                        return $city;
                    }
                }
            }
        }
        return $best;
    }

    /** The city this text is, and nothing else: "Yaounde" is, "Douala Bonabéri" is not. For one spelling per city. */
    public static function exact(?string $text): ?array
    {
        $t = self::plain($text);
        foreach ($t === '' ? [] : self::all() as $city) {
            if (in_array($t, $city['words'], true)) {
                return $city;
            }
        }
        return null;
    }

    /** Two written cities are the same place ("Yaounde", "Yaoundé"). */
    public static function same(?string $a, ?string $b): bool
    {
        [$x, $y] = [self::find($a), self::find($b)];
        return $x && $y ? $x['id'] === $y['id'] : self::plain($a) === self::plain($b);
    }

    /** The active ride area at a point: ['id', 'name'], or null. $served: only areas open for rides. */
    public static function zoneAt(float|string|null $lat, float|string|null $lng, bool $served = true): ?array
    {
        if (!self::point($lat, $lng)) {
            return null;
        }
        [$lat, $lng] = [(float)$lat, (float)$lng];
        // Smallest first: a point in two areas is always in the same one.
        foreach (self::areas() as $area) {
            if ($served && !$area['active']) {
                continue;
            }
            [$s, $w, $n, $e] = $area['box'];
            if ($lat >= $s && $lat <= $n && $lng >= $w && $lng <= $e && self::inside($area['ring'], $lat, $lng)) {
                return ['id' => $area['id'], 'name' => $area['name']];
            }
        }
        return null;
    }

    /** Is this point in that ride area. */
    public static function inZone(string $zoneId, float $lat, float $lng): bool
    {
        foreach (self::areas() as $area) {
            if ($area['id'] === $zoneId) {
                return self::inside($area['ring'], $lat, $lng);
            }
        }
        return false;
    }

    /**
     * How much of the smaller of two areas lies in the other, 0 to 1 (400 points sampled): for
     * the admin drawing an area. $ring: [[lat, lng], ...].
     * @return array{name:string,share:float}|null the area it covers most
     */
    public static function overlap(array $ring, ?string $exceptId = null): ?array
    {
        $worst = null;
        $box = [min(array_column($ring, 0)), min(array_column($ring, 1)), max(array_column($ring, 0)), max(array_column($ring, 1))];
        foreach (self::areas() as $area) {
            if ($area['id'] === $exceptId || !$area['active'] || $area['box'][0] > $box[2] || $area['box'][2] < $box[0] || $area['box'][1] > $box[3] || $area['box'][3] < $box[1]) {
                continue;
            }
            $share = max(self::shareInside($ring, $box, $area['ring']), self::shareInside($area['ring'], $area['box'], $ring));
            if ($share > ($worst['share'] ?? 0)) {
                $worst = ['name' => $area['name'], 'share' => $share];
            }
        }
        return $worst;
    }

    private static function shareInside(array $ring, array $box, array $other): float
    {
        $in = $both = 0;
        for ($i = 0; $i < 20; $i++) {
            for ($j = 0; $j < 20; $j++) {
                $lat = $box[0] + ($box[2] - $box[0]) * ($i + 0.5) / 20;
                $lng = $box[1] + ($box[3] - $box[1]) * ($j + 0.5) / 20;
                if (self::inside($ring, $lat, $lng)) {
                    $in++;
                    $both += self::inside($other, $lat, $lng) ? 1 : 0;
                }
            }
        }
        return $in ? $both / $in : 0.0;
    }

    /**
     * The city this request is about: the point it carries, else the ride area it names, else
     * where the signed-in person was last seen. $lat/$lng: a better point, when the caller has one.
     */
    public static function forRequest($request, float|string|null $lat = null, float|string|null $lng = null): ?array
    {
        $lat ??= $request->input('latitude') ?? $request->input('lat');
        $lng ??= $request->input('longitude') ?? $request->input('lng');
        if ($city = self::at($lat, $lng)) {
            return $city;
        }
        if ($city = self::get($request->header('cityId') ?: null)) {
            return $city;
        }
        if ($city = self::ofZone($request->header('zoneId'))) {
            return $city;
        }
        return self::get(auth('api')->user()?->city_id);
    }

    /** The city of a ride area (the main one, when several are served together). */
    public static function ofZone(?string $zoneId): ?array
    {
        if (!$zoneId || $zoneId === 'null') {
            return null;
        }
        foreach (self::all() as $city) {
            if ($city['zone_id'] === $zoneId && $city['area_id'] === $city['id']) {
                return $city;
            }
        }
        return null;
    }

    /** @return array[] the cities open for rides, main cities only, in the admin's order */
    public static function open(): array
    {
        return array_values(array_filter(self::all(), fn($c) => $c['area_id'] === $c['id'] && $c['status'] === City::OPEN));
    }

    /** The city's name in this language: "Limbe" / "Limbé". */
    public static function label(?array $city, ?string $locale = null): ?string
    {
        return $city ? (($locale ?? app()->getLocale()) === 'fr' && $city['name_fr'] ? $city['name_fr'] : $city['name']) : null;
    }

    public static function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $p = M_PI / 180;
        $d = 0.5 - cos(($lat2 - $lat1) * $p) / 2 + cos($lat1 * $p) * cos($lat2 * $p) * (1 - cos(($lng2 - $lng1) * $p)) / 2;
        return 12742 * asin(min(1, sqrt($d)));
    }

    public static function plain(?string $text): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string)$text))));
    }

    private static function nearest(array $cities, float $lat, float $lng): ?array
    {
        $best = null;
        $km = INF;
        foreach ($cities as $city) {
            $d = self::km($city['lat'], $city['lng'], $lat, $lng);
            if ($d < $km) {
                [$best, $km] = [$city, $d];
            }
        }
        return $best;
    }

    private static function point($lat, $lng): bool
    {
        return is_numeric($lat) && is_numeric($lng) && abs((float)$lat) <= 90 && abs((float)$lng) <= 180 && ((float)$lat != 0 || (float)$lng != 0);
    }

    private static function load(): array
    {
        if (!Schema::hasTable('cities')) {
            return [];
        }
        $rows = City::query()->orderBy('sort')->orderBy('name')->get()->keyBy('id');
        $out = [];
        foreach ($rows as $row) {
            $main = $row->parent_id && isset($rows[$row->parent_id]) ? $rows[$row->parent_id] : $row;
            $words = collect([$row->name, $row->name_fr, str_replace('-', ' ', $row->slug)])->merge($row->aliases ?? [])
                ->map(fn($w) => self::plain($w))->filter()->unique()->values()->all();
            $out[$row->id] = [
                'id' => $row->id, 'area_id' => $main->id, 'name' => $row->name, 'name_fr' => $row->name_fr, 'slug' => $row->slug,
                'words' => $words, 'region' => $row->region, 'lat' => $row->latitude, 'lng' => $row->longitude, 'reach_km' => $row->reach_km,
                'zone_id' => $main->zone_id, 'status' => $main->status, 'services' => $main->services ?? [],
                'settings' => array_merge($main->settings ?? [], $row->is($main) ? [] : array_intersect_key($row->settings ?? [], ['neighbourhoods' => 1, 'landmark' => 1])),
                'papers' => $main->driver_papers ?? [], 'factor' => $main->route_factor, 'speed' => $main->speed_kmh,
            ];
        }
        return $out;
    }

    /** Ride areas (zones), smallest first: id, name, active, box, ring of [lat, lng]. */
    private static function areas(): array
    {
        return self::$areas ??= Cache::remember(self::ZONES, 600, function () {
            $out = [];
            foreach (Zone::query()->get() as $zone) {
                $ring = [];
                foreach ($zone->coordinates?->getGeometries()[0]?->getGeometries() ?? [] as $p) {
                    $ring[] = [(float)$p->latitude, (float)$p->longitude];
                }
                if (count($ring) < 4) {
                    continue;
                }
                $lats = array_column($ring, 0);
                $lngs = array_column($ring, 1);
                $area = 0;
                for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
                    $area += ($ring[$j][1] + $ring[$i][1]) * ($ring[$j][0] - $ring[$i][0]);
                }
                $out[] = ['id' => (string)$zone->id, 'name' => $zone->name, 'active' => (bool)$zone->is_active,
                    'box' => [min($lats), min($lngs), max($lats), max($lngs)], 'ring' => $ring, 'size' => abs($area / 2)];
            }
            usort($out, fn($a, $b) => $a['size'] <=> $b['size']);
            return $out;
        });
    }

    /** Is the point inside the ring (even-odd rule). */
    public static function inside(array $ring, float $lat, float $lng): bool
    {
        $in = false;
        for ($i = 0, $j = count($ring) - 1; $i < count($ring); $j = $i++) {
            [$yi, $xi] = $ring[$i];
            [$yj, $xj] = $ring[$j];
            if (($yi > $lat) !== ($yj > $lat) && $lng < ($xj - $xi) * ($lat - $yi) / (($yj - $yi) ?: 1e-12) + $xi) {
                $in = !$in;
            }
        }
        return $in;
    }
}
