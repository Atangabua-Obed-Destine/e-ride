<?php

namespace Modules\PlaceManagement\Service;

use Illuminate\Support\Collection;
use Modules\PlaceManagement\Entities\DropFare;
use Modules\PlaceManagement\Entities\Landmark;
use Modules\PlaceManagement\Entities\Place;
use Modules\PlaceManagement\Lib\LocalSettings;
use Modules\UserManagement\Entities\UserAddress;
use Modules\ZoneManagement\Lib\Cities;

/**
 * Landmarks in the place search. The app already reads Google's autocomplete
 * shape (data.suggestions[].placePrediction), so landmarks and the rider's
 * saved places are sent in that same shape, ahead of Google's results, with a
 * placeId the details call recognises: "landmark:<uuid>" or "saved:<id>".
 */
class LandmarkService
{
    public const LANDMARK = 'landmark:';
    public const SAVED = 'saved:';
    public const CITY = 'eride-city:';

    /**
     * Saved places, then landmarks, matching what was typed: those of $city (where the person is),
     * or of the city they wrote ("market douala"), then the same name in other cities. $lat, $lng:
     * where they are, to show how far each one is.
     */
    public function suggestions(string $text, ?string $userId, ?array $city = null, $lat = null, $lng = null, bool $always = false): array
    {
        $text = trim($text);
        // $always: Google gives nothing, so landmarks answer even where the admin turned them off.
        if (mb_strlen($text) < 2 || (!$always && !LocalSettings::landmarks())) {
            return [];
        }
        $out = [];
        foreach ($this->saved($userId, $text, 3) as $address) {
            $out[] = $this->savedSuggestion($address);
        }
        $limit = LocalSettings::all()['search_results'];
        [$words, $written] = $this->withoutCity($text);
        $city = $written ?? $city;
        $found = $this->search($words, $limit, $city);
        if ($city && $found->count() < $limit) {
            // The same words in another city, named so nobody rides to the wrong market.
            // A city was written: elsewhere only what carries that name too ("Douala Road"), not "Abakwa" for "Akwa Douala".
            $found = $found->concat($this->search($written ? $text : $words, $limit, $city, true)
                ->filter(fn($l) => !$written || (Cities::find($l->name . ' ' . $l->aliases)['id'] ?? null) === $written['id']))->take($limit);
        }
        foreach ($found as $landmark) {
            $out[] = $this->landmarkSuggestion($landmark, $city, $lat, $lng);
        }
        if (!$always) {
            return $out;
        }
        // Google away: a city's own name still finds the city ("Douala", "Yaou…", "doula"); and a place we
        // do not know in a city we do ("Akwa Douala") opens the map on that city.
        $cities = $this->cities($text);
        return $cities ? array_merge($cities, $out) : array_merge($out, $written ? [$this->citySuggestion($written)] : []);
    }

    /** Cities named by this text, or beginning with it. The app answers one that is far with the bus. */
    protected function cities(string $text): array
    {
        $plain = Cities::plain($text);
        $exact = Cities::exact($text);
        $found = $exact ? [$exact] : (mb_strlen($plain) < 3 ? [] : array_slice(array_values(array_filter(Cities::all(), fn($c) => collect($c['words'])->contains(fn($w) => str_starts_with($w, $plain)))), 0, 3));
        if (!$found && strlen($plain) >= 5) {
            // One slip of the finger, the first letter right: "doula", "yaunde", "bamend".
            $found = array_slice(array_values(array_filter(Cities::all(), fn($c) => collect($c['words'])->contains(fn($w) => $w[0] === $plain[0] && levenshtein($w, $plain) === 1))), 0, 2);
        }
        return array_map(fn($c) => $this->citySuggestion($c), $found);
    }

    protected function citySuggestion(array $city): array
    {
        return $this->suggestion(self::CITY . $city['id'], Cities::label($city), translate(\Modules\BusManagement\Lib\CameroonRegions::REGIONS[$city['region']] ?? 'Cameroon'), 'city');
    }

    /** "main market douala" is "main market" in Douala. A city alone stays as it was typed. @return array{0:string,1:?array} */
    protected function withoutCity(string $text): array
    {
        $city = Cities::find($text);
        if (!$city) {
            return [$text, null];
        }
        $rest = ' ' . Cities::plain($text) . ' ';
        foreach ($city['words'] as $word) {
            $rest = str_replace(' ' . $word . ' ', ' ', $rest);
        }
        $rest = trim(preg_replace('/ (in|at|to|a|au|de|du|near|pres) /', ' ', ' ' . trim($rest) . ' '));
        return mb_strlen($rest) >= 2 ? [$rest, $city] : [$text, $city];
    }

    /** Nothing typed yet: the rider's saved places and the most used landmarks of their city. */
    public function startList(?string $userId, ?array $city = null, $lat = null, $lng = null): array
    {
        if (!LocalSettings::landmarks()) {
            return [];
        }
        $out = [];
        foreach ($this->saved($userId, null, 5) as $address) {
            $out[] = $this->savedSuggestion($address);
        }
        if (($n = LocalSettings::all()['popular_results']) > 0) {
            foreach (Landmark::where('is_active', 1)->inCity($city)->orderByDesc('uses')->orderBy('name')->limit($n)->get() as $landmark) {
                $out[] = $this->landmarkSuggestion($landmark, $city, $lat, $lng);
            }
        }
        return $out;
    }

    /**
     * @return Collection<Landmark> names starting with the text first, then other matches, most used first.
     * With a city: only that city's, or ($elsewhere) only the others'.
     */
    public function search(string $text, int $limit, ?array $city = null, bool $elsewhere = false): Collection
    {
        $ids = Cities::together($city);
        $active = fn() => Landmark::where('is_active', 1)->when($ids, fn($q) => $elsewhere
            ? $q->where(fn($w) => $w->whereNull('city_id')->orWhereNotIn('city_id', $ids)) : $q->whereIn('city_id', $ids));
        $where = $ids ? ':' . ($elsewhere ? 'not' : '') . $city['area_id'] : '';
        $like = '%' . addcslashes($text, '%_\\') . '%';
        $starts = addcslashes($text, '%_\\') . '%';
        $found = $active()
            ->where(fn($q) => $q->where('name', 'like', $like)->orWhere('aliases', 'like', $like)->orWhere('area', 'like', $like))
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 WHEN aliases LIKE ? THEN 1 ELSE 2 END', [$starts, $like])
            ->orderByDesc('uses')->orderBy('name')
            ->limit($limit)->get();
        if ($found->count() >= $limit) {
            return $found;
        }
        // Not typed exactly as saved: any word order and a typo forgiven ("chemist city", "nkwen markt").
        $smart = \App\Lib\SmartSearch::parse($text, 'landmarks' . $where, fn() => $active()->get(['name', 'aliases', 'area'])
            ->flatMap(fn(Landmark $l) => [$l->name, (string)$l->aliases, (string)$l->area]));
        if ($smart->isEmpty()) {
            return $found;
        }
        $more = $smart->rank(
            $smart->constrain($active(), ['name', 'aliases', 'area'])->orderByDesc('uses')->orderBy('name')->limit(200)->get(),
            fn(Landmark $l) => [(string)$l->name => 3, (string)$l->aliases => 2.5, (string)$l->area => 1]
        );
        return $found->concat($more->reject(fn($l) => $found->contains('id', $l->id)))->take($limit)->values();
    }

    /** The details call for a landmark or saved place, in Google's place-details shape. Null if not one of ours. */
    public function details(string $placeId): ?array
    {
        if (str_starts_with($placeId, self::LANDMARK)) {
            $landmark = Landmark::where('is_active', 1)->find(substr($placeId, strlen(self::LANDMARK)));
            if (!$landmark) {
                return null;
            }
            $landmark->increment('uses');
            return $this->place($placeId, $landmark->fullName(), $landmark->name, $landmark->latitude, $landmark->longitude);
        }
        if (str_starts_with($placeId, self::SAVED)) {
            $address = UserAddress::where('user_id', auth('api')->id())->find(substr($placeId, strlen(self::SAVED)));
            if (!$address) {
                return null;
            }
            return $this->place($placeId, $address->address, $address->address_label ?: $address->address, (float)$address->latitude, (float)$address->longitude);
        }
        if (str_starts_with($placeId, self::CITY) && ($city = Cities::get(substr($placeId, strlen(self::CITY))))) {
            return $this->place($placeId, Cities::label($city), Cities::label($city), $city['lat'], $city['lng']);
        }
        return null;
    }

    public function isOurs(string $placeId): bool
    {
        return str_starts_with($placeId, self::LANDMARK) || str_starts_with($placeId, self::SAVED) || str_starts_with($placeId, self::CITY);
    }

    /** Every active Explore Bamenda place not imported yet becomes a landmark. Returns how many. */
    public function importPlaces(): int
    {
        $done = Landmark::whereNotNull('place_id')->pluck('place_id')->all();
        $count = 0;
        foreach (Place::where('is_active', 1)->whereNotIn('id', $done)->get() as $place) {
            Landmark::create([
                'name' => mb_substr($place->name, 0, 120),
                'area' => $this->areaOf($place->address),
                'latitude' => $place->latitude,
                'longitude' => $place->longitude,
                'zone_id' => $place->zone_id ?: $this->zoneAt($place->latitude, $place->longitude),
                'place_id' => $place->id,
                'is_active' => 1,
            ]);
            $count++;
        }
        return $count;
    }

    /**
     * Merges a duplicate into another landmark: its name and other names become other
     * names of the kept one, the use counts add up, and its drop fares move over. A route
     * that would now join a landmark to itself is removed; one that repeats an existing
     * route (same landmarks and vehicle) is turned off. The duplicate is deleted.
     *
     * @return array{moved: int, removed: int, turned_off: int}
     */
    public function merge(Landmark $duplicate, Landmark $keep): array
    {
        return \DB::transaction(function () use ($duplicate, $keep) {
            $seen = [mb_strtolower(trim($keep->name)) => true];
            $aliases = [];
            foreach ([...$keep->aliasList(), $duplicate->name, ...$duplicate->aliasList()] as $alias) {
                $key = mb_strtolower(trim($alias));
                if ($key !== '' && !isset($seen[$key])) {
                    $seen[$key] = true;
                    $aliases[] = trim($alias);
                }
            }
            $keep->update([
                'aliases' => mb_substr(implode("\n", $aliases), 0, 2000) ?: null,
                'uses' => $keep->uses + $duplicate->uses,
                'area' => $keep->area ?: $duplicate->area,
                'place_id' => $keep->place_id ?: $duplicate->place_id,
            ]);

            $count = ['moved' => 0, 'removed' => 0, 'turned_off' => 0];
            $fares = DropFare::where('from_landmark_id', $duplicate->id)->orWhere('to_landmark_id', $duplicate->id)->get();
            foreach ($fares as $fare) {
                $from = $fare->from_landmark_id === $duplicate->id ? $keep->id : $fare->from_landmark_id;
                $to = $fare->to_landmark_id === $duplicate->id ? $keep->id : $fare->to_landmark_id;
                if ($from === $to) {
                    $fare->delete();
                    $count['removed']++;
                    continue;
                }
                $repeat = DropFare::where('id', '!=', $fare->id)->where('vehicle_category_id', $fare->vehicle_category_id)
                    ->where(fn($q) => $q->where(fn($a) => $a->where('from_landmark_id', $from)->where('to_landmark_id', $to))
                        ->orWhere(fn($b) => $b->where('from_landmark_id', $to)->where('to_landmark_id', $from)->where('both_ways', 1)))
                    ->exists();
                $fare->update(['from_landmark_id' => $from, 'to_landmark_id' => $to] + ($repeat ? ['is_active' => 0] : []));
                $count[$repeat ? 'turned_off' : 'moved']++;
            }
            $duplicate->delete();
            return $count;
        });
    }

    /**
     * An address for a point without Google (Google refused: billing, quota, outage),
     * in Google's geocode shape so both apps read it as usual: "Near <landmark>" for
     * the closest landmark within 2 km, else the zone's name, else the coordinates.
     */
    public function addressNear(float $lat, float $lng, string $lang = 'en'): array
    {
        $near = null;
        try {
            $near = Landmark::where('is_active', 1)
                ->whereBetween('latitude', [$lat - 0.02, $lat + 0.02])
                ->whereBetween('longitude', [$lng - 0.02, $lng + 0.02])
                ->get()
                ->map(fn (Landmark $l) => [$l, distanceCalculator(['from_latitude' => $lat, 'from_longitude' => $lng, 'to_latitude' => $l->latitude, 'to_longitude' => $l->longitude])])
                ->filter(fn ($pair) => $pair[1] <= 2.0)
                ->sortBy(fn ($pair) => $pair[1])
                ->first();
        } catch (\Throwable) {
        }
        if ($near) {
            $text = ($lang === 'fr' ? 'Près de ' : 'Near ') . $near[0]->fullName() . ', Cameroon';
        } else {
            // No landmark near: the city, else the ride area, else the numbers.
            $place = Cities::label(Cities::at($lat, $lng), $lang) ?? Cities::zoneAt($lat, $lng)['name'] ?? null;
            $text = $place ? $place . ', Cameroon' : round($lat, 5) . ', ' . round($lng, 5);
        }
        return [
            'results' => [[
                'formatted_address' => $text,
                'geometry' => ['location' => ['lat' => $lat, 'lng' => $lng]],
                'address_components' => [],
                'types' => ['estimated'],
            ]],
            'status' => 'OK',
            'estimated' => true,
        ];
    }

    public function zoneAt(float $lat, float $lng): ?string
    {
        return \Modules\ZoneManagement\Lib\Cities::zoneAt($lat, $lng)['id'] ?? null;
    }

    /** "X4JH+57 Bamenda, Cameroon" → null; "Commercial Avenue, Bamenda, Cameroon" → "Commercial Avenue". */
    protected function areaOf(?string $address): ?string
    {
        $first = trim(explode(',', (string)$address)[0] ?? '');
        if ($first === '' || preg_match('/^[A-Z0-9]{4}\+[A-Z0-9]{2,3}/', $first)) {
            return null;
        }
        return mb_substr($first, 0, 120);
    }

    protected function saved(?string $userId, ?string $text, int $limit): Collection
    {
        if (!$userId) {
            return collect();
        }
        $q = UserAddress::where('user_id', $userId);
        if ($text !== null) {
            $like = '%' . addcslashes($text, '%_\\') . '%';
            $q->where(fn($w) => $w->where('address_label', 'like', $like)->orWhere('address', 'like', $like));
        }
        return $q->latest()->limit($limit)->get();
    }

    protected function savedSuggestion(UserAddress $address): array
    {
        $label = in_array($address->address_label, ['home', 'office', 'others'], true) ? translate($address->address_label) : $address->address_label;
        return $this->suggestion(self::SAVED . $address->id, $label ?: $address->address, $address->address, 'saved_place');
    }

    /** With its city when it is not the one the person is looking in, and how far it is. */
    protected function landmarkSuggestion(Landmark $landmark, ?array $city = null, $lat = null, $lng = null): array
    {
        $its = Cities::get($landmark->city_id);
        $other = $its && (!$city || $its['area_id'] !== $city['area_id']) ? Cities::label($its) : null;
        $where = implode(', ', array_unique(array_filter([$landmark->area, $other])));
        $entry = $this->suggestion(self::LANDMARK . $landmark->id, $landmark->name, $where, 'landmark');
        if (is_numeric($lat) && is_numeric($lng)) {
            // Google's own field for it.
            $entry['placePrediction']['distanceMeters'] = (int)round(Cities::km((float)$lat, (float)$lng, $landmark->latitude, $landmark->longitude) * 1000);
        }
        return $entry;
    }

    /** One entry of Google's autocomplete (New) "suggestions" list. */
    protected function suggestion(string $placeId, string $main, string $secondary, string $type): array
    {
        $text = $secondary !== '' && $secondary !== $main ? $main . ', ' . $secondary : $main;
        return ['placePrediction' => [
            'place' => 'places/' . $placeId,
            'placeId' => $placeId,
            'text' => ['text' => $text, 'matches' => []],
            'structuredFormat' => ['mainText' => ['text' => $main], 'secondaryText' => ['text' => $secondary]],
            'types' => [$type],
        ]];
    }

    /** Google's place-details shape, as far as the apps read it. */
    protected function place(string $placeId, string $address, string $name, float $lat, float $lng): array
    {
        return [
            'id' => $placeId,
            'name' => 'places/' . $placeId,
            'formattedAddress' => $address,
            'shortFormattedAddress' => $address,
            'displayName' => ['text' => $name, 'languageCode' => app()->getLocale()],
            'location' => ['latitude' => $lat, 'longitude' => $lng],
            'types' => [str_starts_with($placeId, self::LANDMARK) ? 'landmark' : 'saved_place'],
        ];
    }
}
