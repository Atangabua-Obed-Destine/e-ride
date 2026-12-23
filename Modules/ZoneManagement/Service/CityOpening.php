<?php

namespace Modules\ZoneManagement\Service;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use MatanYadaev\EloquentSpatial\Objects\LineString;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Objects\Polygon;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Entities\Zone;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;
use RuntimeException;

/**
 * Opening a city, step by step. Most steps are checked by themselves (the area, the prices, the
 * places people name, the drivers, a full rehearsal); two are said by a person: the authorisation
 * and the papers of the town. A city cannot be opened while a needed step is missing.
 */
class CityOpening
{
    /** Steps a person confirms, with what they saw. */
    public const SAID = ['authorisation', 'papers'];
    public const LANDMARKS = 30;
    public const DRIVERS = 15;
    /** A rehearsal older than this says nothing any more. */
    public const TEST_DAYS = 7;

    /** @return array<int, array{key:string,title:string,ok:bool,needed:bool,text:string}> */
    public function steps(City $city): array
    {
        $area = Cities::get($city->id);
        $ids = Cities::together($area);
        $said = $city->checklist ?? [];
        $zone = $city->zone_id ? DB::table('zones')->where('id', $city->zone_id)->whereNull('deleted_at')->first(['id', 'name', 'is_active']) : null;
        $steps = [];
        $add = function (string $key, string $title, bool $ok, string $text, bool $needed = true) use (&$steps) {
            $steps[] = compact('key', 'title', 'ok', 'needed', 'text');
        };
        $word = fn(string $key) => isset($said[$key]['at']) ? trim(($said[$key]['note'] ?? '') . ' (' . ($said[$key]['by'] ?? '') . ', ' . substr((string)$said[$key]['at'], 0, 10) . ')') : null;

        $add('authorisation', 'The authorisation covers this city', $word('authorisation') !== null, $word('authorisation') ?? translate('Say which authorisation allows E-Ride to work here, once it is signed.'));
        $papers = $city->driver_papers ?? [];
        $add('papers', 'What the town asks of drivers is known', $word('papers') !== null, trim(($papers ? translate('Papers asked in the app:') . ' ' . implode(', ', array_column($papers, 'name')) . '. ' : '')
            . ($word('papers') ?? translate('Ask the council which papers drivers need (city registration, QR code, enrolment). Add them below, or say there are none.'))));

        $add('area', 'The ride area is drawn', (bool)$zone?->is_active, !$zone ? translate('Nothing drawn yet.')
            : ($zone->is_active ? translate(key: 'Area: {name}.', replace: ['name' => $zone->name]) : translate(key: 'The area {name} is switched off.', replace: ['name' => $zone->name])));

        [$priced, $missing] = $this->fares($zone?->id);
        $add('fares', 'Every vehicle and parcels have a price', $zone && !$missing, $missing ? translate('No price yet for:') . ' ' . implode(', ', $missing) . '.' : translate(key: '{count} vehicle types priced, and parcels.', replace: ['count' => $priced]));

        $marks = DB::table('landmarks')->where('is_active', 1)->whereIn('city_id', $ids)->count();
        $add('landmarks', 'The places people name are in the search', $marks >= self::LANDMARKS, translate(key: '{count} landmarks, {need} needed.', replace: ['count' => $marks, 'need' => self::LANDMARKS]));

        $care = fn(string $key) => DB::table('places')->where('is_active', 1)->whereNull('deleted_at')->where('explore_category', $key)->whereIn('city_id', $ids)->count();
        [$hospitals, $pharmacies] = [$care('health'), $care('pharmacy')];
        $phone = CitySettings::get('support_phone', $area, businessConfig('business_support_phone')?->value);
        $add('emergency', 'Hospitals, pharmacies and a support line', $hospitals >= 1 && $pharmacies >= 2 && filled($phone), translate(key: '{hospitals} hospitals or clinics, {pharmacies} pharmacies (1 and 2 needed). Support: {phone}.', replace: ['hospitals' => $hospitals, 'pharmacies' => $pharmacies, 'phone' => $phone ?: '-']));

        $managers = DB::table('employee_cities')->join('users', 'users.id', '=', 'employee_cities.user_id')->where('employee_cities.city_id', $city->id)->where('users.is_active', 1)->whereNull('users.deleted_at')->pluck('users.first_name')->all();
        $add('manager', 'Somebody answers for this city', (bool)$managers, $managers ? implode(', ', $managers) : translate('Give a member of staff this city (Employees, then Cities).'));

        $d = $this->drivers($ids);
        $target = (int)CitySettings::get('driver_target', $area, self::DRIVERS);
        $add('drivers', 'Enough drivers are ready', $d['ready'] >= $target && $d['seen'] >= (int)ceil($target / 2), translate(key: '{ready} approved with a vehicle ({target} needed), {seen} seen this week ({half} needed).', replace: ['ready' => $d['ready'], 'target' => $target, 'seen' => $d['seen'], 'half' => (int)ceil($target / 2)]));

        $partners = DB::table('stores')->where('is_active', 1)->whereNull('deleted_at')->whereIn('city_id', $ids)->count() + DB::table('market_shops')->where('status', 'live')->where('kind', 'shop')->whereIn('city_id', $ids)->count();
        $add('partners', 'Restaurants and shops are in', $partners >= 5, translate(key: '{count} so far. Not needed to open rides, but people come back for them.', replace: ['count' => $partners]), false);

        $test = $said['test'] ?? null;
        $fresh = $test && !empty($test['at']) && now()->parse($test['at'])->gt(now()->subDays(self::TEST_DAYS));
        $add('test', 'The rehearsal went through', $fresh && !empty($test['ok']), !$test || empty($test['at']) ? translate('Not run yet.')
            : ($fresh ? (!empty($test['ok']) ? translate('Everything answered.') : translate('Something is missing: see the rehearsal below.')) : translate('Too old: run it again.')) . ' ' . substr((string)$test['at'], 0, 16));
        return $steps;
    }

    public function missing(City $city): array
    {
        return array_values(array_filter($this->steps($city), fn($s) => $s['needed'] && !$s['ok']));
    }

    /** The city's next state, or why not. @throws RuntimeException with words for the page */
    public function move(City $city, string $to, string $by): City
    {
        if ($city->parent_id) {
            throw new RuntimeException(translate(key: '{city} is served with {main}: open that one.', replace: ['city' => $city->name, 'main' => $city->parent?->name]));
        }
        if (!in_array($to, City::STATUSES, true) || $to === $city->status) {
            throw new RuntimeException(translate('Nothing to change.'));
        }
        // A city that was open and only paused starts again without going through everything.
        if ($to === City::OPEN && !($city->status === City::PAUSED && $city->opened_at)) {
            if ($missing = $this->missing($city)) {
                throw new RuntimeException(translate('Not ready to open:') . ' ' . implode(', ', array_map(fn($s) => translate($s['title']), $missing)) . '.');
            }
        }
        if ($to === City::OPEN && !$city->zone_id) {
            throw new RuntimeException(translate('Draw the ride area first.'));
        }
        if (in_array($to, [City::LISTED, City::PREPARING, City::SOON], true) && $city->zone_id
            && $city->status === City::OPEN && DB::table('trip_requests')->where('zone_id', $city->zone_id)->whereIn('current_status', [PENDING, ACCEPTED, OUT_FOR_PICKUP, ONGOING, RETURNING])->exists()) {
            throw new RuntimeException(translate('Trips are under way. Pause the city first, and let them finish.'));
        }
        $first = $to === City::OPEN && !$city->opened_at;
        $said = $city->checklist ?? [];
        $said['moves'] = array_slice(array_merge([['from' => $city->status, 'to' => $to, 'by' => $by, 'at' => now()->toDateTimeString()]], $said['moves'] ?? []), 0, 20);
        $city->update(['status' => $to, 'checklist' => $said] + ($first ? ['opened_at' => now()] : []));
        Cache::forget('landing:zones');
        Cache::forget('landing:bus-cities');
        if ($to === City::OPEN) {
            Zone::where('id', $city->zone_id)->first()?->update(['is_active' => 1]);
            app(CityService::class)->announceOpening($city->fresh());
        }
        return $city->fresh();
    }

    /** What a person confirms ("authorisation", "papers"), or takes back. */
    public function say(City $city, string $key, ?string $note, string $by): void
    {
        $said = $city->checklist ?? [];
        if ($note === null) {
            unset($said[$key]);
        } else {
            $said[$key] = ['note' => $note, 'by' => $by, 'at' => now()->toDateTimeString()];
        }
        $city->update(['checklist' => $said]);
    }

    /**
     * A first ride area without drawing: around the city and the towns served with it, $km beyond
     * each centre. Refined later on the map (Zones). Never over another area.
     */
    public function makeArea(City $city, float $km): Zone
    {
        if ($city->zone_id && DB::table('zones')->where('id', $city->zone_id)->whereNull('deleted_at')->exists()) {
            throw new RuntimeException(translate('This city already has an area. Change it on the Zones page.'));
        }
        $points = [];
        foreach (array_merge([$city], $city->parts()->get()->all()) as $c) {
            for ($i = 0; $i < 16; $i++) {
                $a = 2 * M_PI * $i / 16;
                $points[] = [$c->latitude + $km / 110.57 * sin($a), $c->longitude + $km / (111.32 * cos(deg2rad($c->latitude))) * cos($a)];
            }
        }
        $ring = self::hull($points);
        $ring[] = $ring[0];
        $shape = new Polygon([new LineString(array_map(fn($p) => new Point(round($p[0], 6), round($p[1], 6)), $ring))]);
        $over = Cities::overlap($ring);
        if ($over && $over['share'] > 0.03) {
            throw new RuntimeException(translate(key: 'This would cover part of {name}. Choose a smaller distance.', replace: ['name' => $over['name']]));
        }
        $name = $city->name;
        if (Zone::withTrashed()->where('name', $name)->exists()) {
            $name .= ' ' . now()->format('Y');
        }
        Zone::create(['name' => $name, 'coordinates' => $shape, 'is_active' => 1]);
        $zone = Zone::where('name', $name)->latest('created_at')->firstOrFail();
        // On the map but not open: people cannot book until the city is.
        $city->update(['zone_id' => $zone->id] + ($city->status === City::LISTED ? ['status' => City::PREPARING] : []));
        app(CityTagger::class)->run();
        return $zone;
    }

    /** Prices of another city, as a start: vehicles, parcels, how rides are paid. $percent: dearer or cheaper. */
    public function copyFares(City $city, City $from, float $percent = 0): array
    {
        if (!$city->zone_id || !$from->zone_id || $city->zone_id === $from->zone_id) {
            throw new RuntimeException(translate('Both cities need their ride area first.'));
        }
        $k = 1 + $percent / 100;
        // Amounts change with the percentage and end on 5 FCFA; percentages and times stay.
        $amount = fn($v) => $v === null ? null : round((float)$v * $k / 5) * 5;
        $perKm = fn($v) => $v === null ? null : round((float)$v * $k);
        $scale = function (array $row) use ($amount, $perKm) {
            foreach (['base_fare', 'min_cancellation_fee', 'penalty_fee_for_cancel', 'fee_add_to_next', 'return_fee', 'cancellation_fee', 'booking_deposit', 'upfront_booking_fee', 'someone_else_booking_fee'] as $c) {
                array_key_exists($c, $row) && $row[$c] = $amount($row[$c]);
            }
            foreach (['base_fare_per_km', 'fare_per_km', 'waiting_fee_per_min', 'idle_fee_per_min', 'trip_delay_fee_per_min'] as $c) {
                array_key_exists($c, $row) && $row[$c] = $perKm($row[$c]);
            }
            return $row;
        };
        return DB::transaction(function () use ($city, $from, $scale) {
            $done = ['vehicles' => 0, 'parcels' => 0];
            $new = fn(object $row) => $scale(array_diff_key((array)$row, ['id' => 1, 'created_at' => 1, 'updated_at' => 1, 'deleted_at' => 1]));
            $stamp = ['created_at' => now(), 'updated_at' => now()];
            $default = DB::table('zone_wise_default_trip_fares')->where('zone_id', $from->zone_id)->first();
            $defaultId = DB::table('zone_wise_default_trip_fares')->where('zone_id', $city->zone_id)->value('id');
            if ($default && !$defaultId) {
                $defaultId = (string)\Illuminate\Support\Str::uuid();
                DB::table('zone_wise_default_trip_fares')->insert(array_merge($new($default), ['id' => $defaultId, 'zone_id' => $city->zone_id], $stamp));
            }
            foreach (DB::table('trip_fares')->where('zone_id', $from->zone_id)->get() as $row) {
                if (!DB::table('trip_fares')->where('zone_id', $city->zone_id)->where('vehicle_category_id', $row->vehicle_category_id)->exists()) {
                    DB::table('trip_fares')->insert(array_merge($new($row), ['id' => (string)\Illuminate\Support\Str::uuid(), 'zone_id' => $city->zone_id, 'zone_wise_default_trip_fare_id' => $defaultId], $stamp));
                    $done['vehicles']++;
                }
            }
            $parcel = DB::table('parcel_fares')->where('zone_id', $from->zone_id)->whereNull('deleted_at')->first();
            if ($parcel && !DB::table('parcel_fares')->where('zone_id', $city->zone_id)->whereNull('deleted_at')->exists()) {
                $id = (string)\Illuminate\Support\Str::uuid();
                DB::table('parcel_fares')->insert(array_merge($new($parcel), ['id' => $id, 'zone_id' => $city->zone_id], $stamp));
                foreach (DB::table('parcel_fares_parcel_weights')->where('parcel_fare_id', $parcel->id)->get() as $row) {
                    DB::table('parcel_fares_parcel_weights')->insert(array_merge($new($row), ['parcel_fare_id' => $id, 'zone_id' => $city->zone_id], $stamp));
                    $done['parcels']++;
                }
            }
            return $done;
        });
    }

    /** @return array{0:int,1:string[]} vehicle types with a price in this area, and what has none */
    public function fares(?string $zoneId): array
    {
        $types = DB::table('vehicle_categories')->where('is_active', 1)->whereNull('deleted_at')->pluck('name', 'id');
        // A move's price is agreed with the driver: a truck only has to be on the area's list, at 0 or not.
        $trucks = DB::table('vehicle_categories')->whereIn('type', MOVE_VEHICLE_TYPES)->pluck('id')->all();
        $priced = $zoneId ? DB::table('trip_fares')->where('zone_id', $zoneId)->where(fn($q) => $q->where('base_fare_per_km', '>', 0)->orWhereIn('vehicle_category_id', $trucks))->pluck('vehicle_category_id')->all() : [];
        $missing = $types->except($priced)->values()->all();
        if (!$zoneId || !DB::table('parcel_fares_parcel_weights')->where('zone_id', $zoneId)->exists()) {
            $missing[] = translate('Parcels');
        }
        return [$types->only($priced)->count(), $missing];
    }

    /** @return array{ready:int,seen:int,online:int} */
    public function drivers(array $cityIds): array
    {
        $ready = DB::table('users')->where('users.user_type', DRIVER)->where('users.is_active', 1)->whereNull('users.deleted_at')->where(fn($q) => $q->whereNull('users.is_test_account')->orWhere('users.is_test_account', 0))
            ->join('driver_details', 'driver_details.user_id', '=', 'users.id')->whereIn('driver_details.home_city_id', $cityIds)
            ->whereExists(fn($q) => $q->selectRaw('1')->from('vehicles')->whereColumn('vehicles.driver_id', 'users.id')->where('vehicles.is_active', 1)->whereNull('vehicles.deleted_at'));
        return [
            'ready' => (clone $ready)->count(),
            'seen' => (clone $ready)->whereExists(fn($q) => $q->selectRaw('1')->from('user_last_locations')->whereColumn('user_last_locations.user_id', 'users.id')->where('user_last_locations.updated_at', '>', now()->subDays(7)))->count(),
            'online' => (clone $ready)->where('driver_details.is_online', 1)->count(),
        ];
    }

    /** The smallest ring around these points (monotone chain). @param array<int, array{0:float,1:float}> $points */
    private static function hull(array $points): array
    {
        usort($points, fn($a, $b) => [$a[1], $a[0]] <=> [$b[1], $b[0]]);
        $cross = fn($o, $a, $b) => ($a[1] - $o[1]) * ($b[0] - $o[0]) - ($a[0] - $o[0]) * ($b[1] - $o[1]);
        $half = function (array $list) use ($cross) {
            $h = [];
            foreach ($list as $p) {
                while (count($h) >= 2 && $cross($h[count($h) - 2], $h[count($h) - 1], $p) <= 0) {
                    array_pop($h);
                }
                $h[] = $p;
            }
            array_pop($h);
            return $h;
        };
        return array_merge($half($points), $half(array_reverse($points)));
    }
}
