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
            [$raw, $error] = $this->fetch($this->box($city), array_keys(self::KINDS));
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
                $place = Place::where('map_ref', $row['ref'])->whereNotNull('check_state')->first() ?? new Place();
                $place->fill(['name' => $name, 'category' => $type, 'explore_category' => $category, 'address' => trim(implode(', ', array_filter([$row['area'], $city['name']]))), 'latitude' => $row['lat'], 'longitude' => $row['lng'],
                    'zone_id' => Cities::zoneAt($row['lat'], $row['lng'])['id'] ?? null, 'phone' => mb_substr((string)$row['phone'], 0, 25) ?: null, 'is_active' => 1]);
                $place->source = self::SOURCE;
                $place->map_ref = $row['ref'];
                $place->check_state = null;
                $place->save();
                $done['places']++;
            }
        }
        Cache::forget('landmarks:osm');
        return $done;
    }

    // ------------------------------------------------------------- places for Explore, to check

    /** tag=value => [Explore category, type]. The first that fits: a hotel with a restaurant is a hotel. */
    private const EXPLORE = [
        'tourism=hotel' => ['stay', 'hotel'], 'tourism=guest_house' => ['stay', 'guest_house'], 'tourism=motel' => ['stay', 'lodging'], 'tourism=hostel' => ['stay', 'lodging'], 'tourism=apartment' => ['stay', 'lodging'],
        'amenity=hospital' => ['health', 'hospital'], 'amenity=clinic' => ['health', 'clinic'], 'amenity=doctors' => ['health', 'clinic'], 'healthcare=laboratory' => ['health', 'laboratory'],
        'amenity=pharmacy' => ['pharmacy', 'pharmacy'],
        'tourism=museum' => ['visit', 'museum'], 'tourism=gallery' => ['visit', 'art_gallery'], 'tourism=viewpoint' => ['visit', 'viewpoint'], 'tourism=attraction' => ['visit', 'sight'], 'tourism=zoo' => ['visit', 'park'],
        'historic=monument' => ['visit', 'monument'], 'historic=memorial' => ['visit', 'monument'], 'leisure=park' => ['visit', 'park'], 'leisure=garden' => ['visit', 'park'], 'leisure=nature_reserve' => ['visit', 'park'],
        'natural=beach' => ['visit', 'sight'], 'waterway=waterfall' => ['visit', 'waterfall'],
        'amenity=marketplace' => ['market', 'market'], 'shop=mall' => ['market', 'shopping_mall'], 'shop=supermarket' => ['market', 'shopping_mall'],
        'amenity=bank' => ['bank', 'bank'], 'amenity=bus_station' => ['bus', 'bus_agency'],
        'amenity=restaurant' => ['eat', 'restaurant'], 'amenity=cafe' => ['eat', 'cafe'], 'amenity=fast_food' => ['eat', 'snack_bar'], 'shop=bakery' => ['eat', 'bakery'],
    ];
    /** Of one category in one city: more than a person can look at is no help. */
    private const MOST_EACH = 200;
    /** Said of thousands of places, so it names none of them. */
    private const NAMELESS = ['hotel', 'motel', 'auberge', 'guest house', 'pharmacy', 'pharmacie', 'hospital', 'hopital', 'clinic', 'clinique', 'health center', 'health centre', 'centre de sante', 'centre medical', 'medical center', 'medical centre', 'dispensaire', 'market', 'marche', 'supermarket', 'supermarche',
        'bank', 'banque', 'restaurant', 'snack', 'snack bar', 'bar', 'cafe', 'cafeteria', 'boulangerie', 'bakery', 'park', 'parc', 'jardin', 'garden', 'monument', 'statue', 'beach', 'plage', 'bus station', 'gare routiere', 'gares routieres', 'agence de voyage', 'laboratoire'];

    /**
     * Brings the hotels, hospitals, pharmacies, sights... of a city for Explore. Nobody sees them in
     * the app before somebody at E-Ride looked at them. What E-Ride has, refused or removed before
     * is not brought again. @return array{added:array<string,int>,error:?string}
     */
    public function draw(array $city): array
    {
        [$raw, $error] = $this->fetch($this->box($city), array_keys(self::EXPLORE));
        if ($error) {
            return ['added' => [], 'error' => $error];
        }
        $area = Cities::together($city);
        $known = Place::withoutGlobalScope('admin_city')->withTrashed()->whereIn('city_id', $area)->get(['name', 'latitude', 'longitude', 'map_ref']);
        $refs = $known->pluck('map_ref')->filter()->flip();
        $seen = [];
        foreach ($known as $p) {
            $seen[self::sign($p->name)][] = [(float)$p->latitude, (float)$p->longitude];
        }
        $quarters = Landmark::withoutGlobalScope('admin_city')->whereIn('city_id', $area)->whereNotNull('area')->where('area', '!=', '')->get(['area', 'latitude', 'longitude']);
        $added = [];
        foreach ($this->places($raw, $city) as $row) {
            $sign = self::sign($row['name']);
            if (isset($refs[$row['ref']]) || ($added[$row['explore']] ?? 0) >= self::MOST_EACH) {
                continue;
            }
            foreach ($seen[$sign] ?? [] as [$lat, $lng]) {
                if (Cities::km($lat, $lng, $row['lat'], $row['lng']) < 0.6) {
                    continue 2;
                }
            }
            $near = $quarters->map(fn($q) => [$q->area, Cities::km($q->latitude, $q->longitude, $row['lat'], $row['lng'])])->sortBy(1)->first();
            $at = Cities::get(Cities::at($row['lat'], $row['lng'])['id']);
            $place = new Place(['name' => $row['name'], 'explore_category' => $row['explore'], 'category' => $row['type'],
                'address' => mb_substr(implode(', ', array_unique(array_filter([$row['street'], $near && $near[1] <= 1.2 ? $near[0] : $row['quarter'], $at['name']]))), 0, 250),
                'latitude' => $row['lat'], 'longitude' => $row['lng'], 'zone_id' => Cities::zoneAt($row['lat'], $row['lng'])['id'] ?? null,
                'phone' => $row['phone'], 'whatsapp' => $row['whatsapp'], 'website' => $row['website'], 'is_active' => 0]);
            $place->source = self::SOURCE;
            $place->map_ref = $row['ref'];
            $place->check_state = 'waiting';
            $place->save();
            $seen[$sign][] = [$row['lat'], $row['lng']];
            $added[$row['explore']] = ($added[$row['explore']] ?? 0) + 1;
        }
        return ['added' => $added, 'error' => null];
    }

    /** "Hotel Mansa" and "Mansa Hotel" are one name. */
    private static function sign(string $name): string
    {
        $words = array_diff(explode(' ', Cities::plain($name)), ['the', 'de', 'du', 'des', 'la', 'le', 'les', 'l', 'd', 'of', 'and', 'et', '']);
        sort($words);
        return implode(' ', $words);
    }

    /** What the map answered, as places: those with a phone or a website first (they are looked after), then the most central. */
    private function places(array $elements, array $city): array
    {
        $out = [];
        foreach ($elements as $e) {
            $tags = array_map(fn($v) => trim((string)$v), $e['tags'] ?? []);
            $lat = $e['lat'] ?? $e['center']['lat'] ?? null;
            $lng = $e['lon'] ?? $e['center']['lon'] ?? null;
            $name = preg_replace('/\s+/u', ' ', $tags['name'] ?? '');
            if ($lat === null || $lng === null || mb_strlen($name) < 3 || mb_strlen($name) > 90 || !preg_match('/\p{L}/u', $name) || in_array(Cities::plain($name), self::NAMELESS, true)
                || in_array('yes', [$tags['disused'] ?? '', $tags['abandoned'] ?? '', $tags['demolished'] ?? ''], true) || in_array($tags['opening_hours'] ?? '', ['closed', 'off'], true)) {
                continue;
            }
            $kind = collect(array_keys(self::EXPLORE))->first(fn($k) => ($tags[strtok($k, '=')] ?? null) === substr($k, strpos($k, '=') + 1));
            $at = $kind ? Cities::at((float)$lat, (float)$lng) : null;
            if (!$at || $at['area_id'] !== $city['area_id']) {
                continue;
            }
            $phone = fn(string ...$keys) => collect($keys)->map(fn($k) => trim(preg_split('/[;,\/]/', $tags[$k] ?? '')[0]))->first(fn($v) => strlen(preg_replace('/\D/', '', $v)) >= 8 && strlen($v) <= 25 && preg_match('/^[+()\d\s.\-]+$/', $v));
            $site = $tags['website'] ?? $tags['contact:website'] ?? '';
            $row = ['ref' => substr((string)($e['type'] ?? 'n'), 0, 1) . ($e['id'] ?? ''), 'name' => $name, 'explore' => self::EXPLORE[$kind][0], 'type' => self::EXPLORE[$kind][1], 'lat' => round((float)$lat, 6), 'lng' => round((float)$lng, 6),
                'street' => mb_substr($tags['addr:street'] ?? '', 0, 80), 'quarter' => mb_substr($tags['addr:suburb'] ?? $tags['addr:quarter'] ?? $tags['addr:neighbourhood'] ?? '', 0, 60),
                'phone' => $phone('phone', 'contact:phone', 'contact:mobile', 'mobile'), 'whatsapp' => $phone('contact:whatsapp', 'whatsapp'),
                'website' => preg_match('#^https?://\S+$#i', $site) && strlen($site) <= 250 ? $site : null];
            $row['rank'] = ($row['phone'] || $row['website'] ? 0 : 100) + Cities::km($at['lat'], $at['lng'], $row['lat'], $row['lng']);
            $out[] = $row;
        }
        usort($out, fn($a, $b) => $a['rank'] <=> $b['rank']);
        return $out;
    }

    /** What we already have is marked, not shown twice. */
    private function fresh(Collection $list, array $city): Collection
    {
        $ids = Cities::together($city);
        $marks = Landmark::whereIn('city_id', $ids)->get(['name', 'aliases', 'latitude', 'longitude'])->map(fn($m) => [Cities::plain($m->name), $m->latitude, $m->longitude]);
        // Those still waiting to be looked at do not count: ticking them here is looking at them.
        $places = Place::whereIn('city_id', $ids)->whereNull('check_state')->get(['name', 'latitude', 'longitude'])->map(fn($m) => [Cities::plain($m->name), $m->latitude, $m->longitude]);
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
    private function fetch(array $box, array $kinds): array
    {
        $area = '(' . implode(',', $box) . ')';
        $by = [];
        foreach ($kinds as $kind) {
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
