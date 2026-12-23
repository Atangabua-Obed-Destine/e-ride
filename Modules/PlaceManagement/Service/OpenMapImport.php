<?php

namespace Modules\PlaceManagement\Service;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Modules\PlaceManagement\Entities\Landmark;
use Modules\PlaceManagement\Entities\Place;
use Modules\ZoneManagement\Lib\Cities;
use Throwable;

/**
 * The places people name in a new city, from OpenStreetMap: markets, junctions, hospitals,
 * schools, quarters... A person looks at the list and keeps what is right; nothing is added
 * without that. Hospitals, clinics and pharmacies also become places for emergencies.
 * The data is © OpenStreetMap contributors: that is said wherever it shows.
 */
class OpenMapImport
{
    public const SOURCE = 'osm';
    private const SERVERS = ['https://overpass-api.de/api/interpreter', 'https://overpass.private.coffee/api/interpreter'];
    private const MOST = 600;

    /** tag=value => [what it is, how good a landmark it makes (3: always ticked)] */
    private const KINDS = [
        'amenity=marketplace' => ['Market', 3], 'junction=*' => ['Junction', 3], 'highway=motorway_junction' => ['Junction', 3], 'amenity=hospital' => ['Hospital', 3], 'amenity=university' => ['University', 3],
        'amenity=bus_station' => ['Bus station', 3], 'place=suburb' => ['Quarter', 3], 'place=quarter' => ['Quarter', 3], 'place=neighbourhood' => ['Quarter', 3], 'leisure=stadium' => ['Stadium', 3],
        'amenity=townhall' => ['Council', 3], 'amenity=clinic' => ['Clinic', 2], 'amenity=pharmacy' => ['Pharmacy', 2], 'amenity=police' => ['Police', 2], 'amenity=college' => ['College', 2], 'amenity=school' => ['School', 2],
        'amenity=courthouse' => ['Court', 2], 'amenity=place_of_worship' => ['Church or mosque', 2], 'tourism=hotel' => ['Hotel', 2], 'shop=supermarket' => ['Supermarket', 2], 'shop=mall' => ['Shopping centre', 2],
        'office=government' => ['Government office', 2], 'amenity=fuel' => ['Fuel station', 1], 'amenity=bank' => ['Bank', 1], 'highway=bus_stop' => ['Bus stop', 1], 'tourism=attraction' => ['Place to visit', 1], 'amenity=cinema' => ['Cinema', 1],
    ];
    private const CARE = ['amenity=hospital' => ['health', 'hospital'], 'amenity=clinic' => ['health', 'clinic'], 'amenity=pharmacy' => ['pharmacy', 'pharmacy']];

    /** What the map has in this city's area, best landmarks first; kept a day. @return array{list:array,error:?string} */
    public function find(array $city, bool $again = false): array
    {
        $key = 'open_map:' . $city['area_id'];
        if ($again) {
            Cache::forget($key);
        }
        $list = Cache::get($key);
        if ($list === null) {
            [$raw, $error] = $this->fetch($this->box($city));
            if ($error) {
                return ['list' => [], 'error' => $error];
            }
            $list = $this->read($raw, $city);
            Cache::put($key, $list, now()->addDay());
        }
        return ['list' => $this->fresh(collect($list), $city)->all(), 'error' => null];
    }

    /** Adds the chosen ones. @param string[] $refs @return array{landmarks:int,places:int} */
    public function add(array $city, array $refs, array $names = []): array
    {
        $done = ['landmarks' => 0, 'places' => 0];
        $refs = array_flip($refs);
        foreach ($this->fresh(collect(Cache::get('open_map:' . $city['area_id'], [])), $city) as $row) {
            if (!isset($refs[$row['ref']])) {
                continue;
            }
            $name = mb_substr(trim($names[$row['ref']] ?? '') ?: $row['name'], 0, 120);
            if (!$row['known']) {
                $mark = new Landmark(['name' => $name, 'aliases' => implode("\n", $row['aliases']), 'area' => $row['area'], 'latitude' => $row['lat'], 'longitude' => $row['lng'], 'zone_id' => Cities::zoneAt($row['lat'], $row['lng'])['id'] ?? null, 'is_active' => 1]);
                $mark->source = self::SOURCE;
                $mark->save();
                $done['landmarks']++;
            }
            if ($row['care'] && !$row['known_place']) {
                [$category, $type] = $row['care'];
                $place = new Place(['name' => $name, 'category' => $type, 'explore_category' => $category, 'address' => trim(implode(', ', array_filter([$row['area'], $city['name']]))), 'latitude' => $row['lat'], 'longitude' => $row['lng'],
                    'zone_id' => Cities::zoneAt($row['lat'], $row['lng'])['id'] ?? null, 'phone' => $row['phone'], 'is_active' => 1]);
                $place->source = self::SOURCE;
                $place->save();
                $done['places']++;
            }
        }
        Cache::forget('landmarks:osm');
        return $done;
    }

    /** What we already have is marked, not shown twice. */
    private function fresh(Collection $list, array $city): Collection
    {
        $ids = Cities::together($city);
        $marks = Landmark::whereIn('city_id', $ids)->get(['name', 'aliases', 'latitude', 'longitude'])->map(fn($m) => [Cities::plain($m->name), $m->latitude, $m->longitude]);
        $places = Place::whereIn('city_id', $ids)->get(['name', 'latitude', 'longitude'])->map(fn($m) => [Cities::plain($m->name), $m->latitude, $m->longitude]);
        $near = fn(Collection $all, array $row) => $all->contains(fn($m) => $m[0] === Cities::plain($row['name']) && Cities::km($m[1], $m[2], $row['lat'], $row['lng']) < 0.6);
        return $list->map(fn($row) => $row + ['known' => $near($marks, $row), 'known_place' => $near($places, $row)])
            ->reject(fn($row) => $row['known'] && (!$row['care'] || $row['known_place']))->values();
    }

    /** @return array{0:float,1:float,2:float,3:float} south, west, north, east */
    private function box(array $city): array
    {
        $out = [90, 180, -90, -180];
        foreach (Cities::together($city) as $id) {
            $c = Cities::get($id);
            $km = min(12, max(4, $c['reach_km'] ?: 8));
            $lat = $km / 110.6;
            $lng = $km / (111.3 * cos(deg2rad($c['lat'])));
            $out = [min($out[0], $c['lat'] - $lat), min($out[1], $c['lng'] - $lng), max($out[2], $c['lat'] + $lat), max($out[3], $c['lng'] + $lng)];
        }
        return array_map(fn($v) => round($v, 5), $out);
    }

    /** @return array{0:array,1:?string} */
    private function fetch(array $box): array
    {
        $area = '(' . implode(',', $box) . ')';
        $by = [];
        foreach (array_keys(self::KINDS) as $kind) {
            [$tag, $value] = explode('=', $kind);
            $by[$tag][] = $value;
        }
        $parts = '';
        foreach ($by as $tag => $values) {
            $parts .= in_array('*', $values, true) ? "nwr[\"name\"][\"$tag\"]$area;" : "nwr[\"name\"][\"$tag\"~\"^(" . implode('|', $values) . ")$\"]$area;";
        }
        // Free servers, busy now and then: the first is asked twice, a moment apart, then the other.
        foreach ([self::SERVERS[0], self::SERVERS[0], self::SERVERS[1]] as $i => $server) {
            $i === 1 && usleep(app()->runningUnitTests() ? 0 : 3000000);
            try {
                $answer = Http::asForm()->withUserAgent('city-landmarks/1.0')->connectTimeout(5)->timeout(40)->post($server, ['data' => "[out:json][timeout:35];($parts);out center tags 4000;"]);
                if ($answer->successful() && is_array($answer->json('elements'))) {
                    return [$answer->json('elements'), null];
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        return [[], translate('OpenStreetMap does not answer right now. Try again in a few minutes.')];
    }

    private function read(array $elements, array $city): array
    {
        $quarters = $rows = [];
        foreach ($elements as $e) {
            $tags = $e['tags'] ?? [];
            $lat = $e['lat'] ?? $e['center']['lat'] ?? null;
            $lng = $e['lon'] ?? $e['center']['lon'] ?? null;
            $name = trim((string)($tags['name'] ?? ''));
            if ($lat === null || mb_strlen($name) < 3 || mb_strlen($name) > 90 || !preg_match('/\p{L}/u', $name)) {
                continue;
            }
            $kind = collect(array_keys(self::KINDS))->first(function ($k) use ($tags) {
                [$tag, $value] = explode('=', $k);
                return isset($tags[$tag]) && ($value === '*' || $tags[$tag] === $value);
            });
            if (!$kind) {
                continue;
            }
            [$what, $good] = self::KINDS[$kind];
            $row = ['ref' => substr((string)$e['type'], 0, 1) . $e['id'], 'name' => $name, 'what' => $what, 'good' => $good, 'lat' => round((float)$lat, 6), 'lng' => round((float)$lng, 6), 'area' => null,
                'aliases' => collect([$tags['name:en'] ?? null, $tags['name:fr'] ?? null, $tags['alt_name'] ?? null, $tags['old_name'] ?? null, $tags['short_name'] ?? null])->filter()->flatMap(fn($v) => explode(';', $v))->map(fn($v) => trim($v))->reject(fn($v) => $v === '' || $v === $name)->unique()->values()->all(),
                'phone' => mb_substr((string)($tags['phone'] ?? $tags['contact:phone'] ?? ''), 0, 30) ?: null, 'care' => self::CARE[$kind] ?? null];
            // Inside the city (or a town served with it), not the next one.
            $at = Cities::at($row['lat'], $row['lng']);
            if ($at && $at['area_id'] !== $city['area_id']) {
                continue;
            }
            $rows[] = $row;
            if ($what === 'Quarter') {
                $quarters[] = $row;
            }
        }
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            // The quarter it is in, so "Total" at two crossroads are two places.
            $q = collect($quarters)->reject(fn($q) => $q['ref'] === $row['ref'])->sortBy(fn($q) => Cities::km($q['lat'], $q['lng'], $row['lat'], $row['lng']))->first();
            if ($q && $row['what'] !== 'Quarter' && Cities::km($q['lat'], $q['lng'], $row['lat'], $row['lng']) <= 1.5) {
                $row['area'] = $q['name'];
            }
            $plain = Cities::plain($row['name']);
            foreach ($seen[$plain] ?? [] as [$lat, $lng]) {
                if (Cities::km($lat, $lng, $row['lat'], $row['lng']) < 0.6) {
                    continue 2;
                }
            }
            $seen[$plain][] = [$row['lat'], $row['lng']];
            $out[] = $row;
        }
        // Best first; a name found many times over is a brand, not a landmark.
        return collect($out)->map(fn($r) => ['good' => count($seen[Cities::plain($r['name'])]) > 3 ? 0 : $r['good']] + $r)
            ->sortBy(fn($r) => [-$r['good'], $r['what'], $r['name']])->take(self::MOST)->values()->all();
    }
}
