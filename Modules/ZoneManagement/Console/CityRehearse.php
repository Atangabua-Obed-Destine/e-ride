<?php

namespace Modules\ZoneManagement\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\UserManagement\Entities\User;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;
use Throwable;

/**
 * The rehearsal of a city: what a customer there would do, asked of E-Ride for real (search,
 * prices of each vehicle, a parcel, food, an emergency, a far town), as a tester, before anybody
 * can. Nothing it does stays: one transaction, rolled back. The result is kept on the city.
 *   php artisan city:rehearse buea        php artisan city:rehearse --waiting   (asked for in the panel)
 */
class CityRehearse extends Command
{
    protected $signature = 'city:rehearse {city? : slug or id} {--waiting : The cities whose page asked for it}';

    protected $description = 'Try everything a customer would do in a city that is being prepared';

    private array $lines = [];

    public function handle(): int
    {
        $cities = $this->option('waiting') ? self::waiting() : City::where('slug', $this->argument('city'))->orWhere('id', (int)$this->argument('city'))->get();
        foreach ($cities as $city) {
            $result = $this->rehearse($city);
            $said = $city->fresh()->checklist ?? [];
            $said['test'] = $result;
            $city->update(['checklist' => $said]);
            foreach ($result['lines'] as $l) {
                $this->line(($l['ok'] ? 'ok    ' : ($l['needed'] ? 'FAIL  ' : 'warn  ')) . $l['what'] . '  ' . $l['text']);
            }
            $this->line($city->name . ': ' . ($result['ok'] ? 'ready' : 'not ready'));
        }
        return self::SUCCESS;
    }

    /** Cities somebody pressed "Rehearse" for. */
    public static function waiting()
    {
        return City::whereNull('parent_id')->whereNotNull('checklist->test->asked')->get()->filter(fn($c) => empty($c->checklist['test']['at']) || $c->checklist['test']['at'] < $c->checklist['test']['asked'])->values();
    }

    /** @return array{at:string,ok:bool,lines:array} */
    public function rehearse(City $city): array
    {
        $this->lines = [];
        DB::beginTransaction();
        try {
            $this->walk($city);
        } catch (Throwable $e) {
            report($e);
            $this->note('Rehearsal', false, mb_substr($e->getMessage(), 0, 160));
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Auth::guard('api')->forgetUser();
        }
        $asked = $city->fresh()->checklist['test']['asked'] ?? null;
        return ['asked' => $asked, 'at' => now()->toDateTimeString(), 'lines' => $this->lines, 'ok' => !collect($this->lines)->contains(fn($l) => $l['needed'] && !$l['ok'])];
    }

    private function walk(City $city): void
    {
        $area = Cities::get($city->id);
        if (!$area || !$area['zone_id'] || !($zone = collect(DB::table('zones')->where('id', $area['zone_id'])->whereNull('deleted_at')->get(['id', 'is_active']))->first()) || !$zone->is_active) {
            $this->note('Ride area', false, translate('The ride area is not drawn, or is off.'));
            return;
        }
        $email = Str::random(12) . '@test.invalid';
        User::forceCreate(['first_name' => 'Rehearsal', 'last_name' => $city->name, 'email' => $email, 'phone' => '+2370' . random_int(10000000, 99999999), 'password' => bcrypt(Str::random(20)), 'user_type' => CUSTOMER, 'is_active' => 1, 'is_test_account' => 1]);
        $tester = User::where('email', $email)->firstOrFail();
        \Modules\UserManagement\Entities\UserAccount::firstOrCreate(['user_id' => $tester->id]);
        $level = \Modules\UserManagement\Entities\UserLevel::where('user_type', CUSTOMER)->orderBy('sequence')->first();
        $level && $tester->forceFill(['user_level_id' => $level->id])->save();
        $tester = $tester->fresh();

        // 1. What the app says on opening.
        [$ms, $code, $b] = $this->send('GET', '/api/customer/city', ['lat' => $city->latitude, 'lng' => $city->longitude], $tester);
        $this->note('The app opens there', $code === 200 && ($b['data']['open'] ?? false), $code === 200 ? ($b['data']['city']['name'] ?? translate('no city')) : 'HTTP ' . $code, $ms);

        // 2. Rides between places of the city, every vehicle.
        $places = DB::table('landmarks')->where('is_active', 1)->whereIn('city_id', Cities::together($area))->orderByDesc('uses')->inRandomOrder()->limit(60)->get(['name', 'latitude', 'longitude'])
            ->filter(fn($p) => Cities::inZone($area['zone_id'], $p->latitude, $p->longitude))->values();
        $pairs = $this->pairs($places, $city, $area['zone_id']);
        $types = DB::table('trip_fares')->join('vehicle_categories', 'vehicle_categories.id', '=', 'trip_fares.vehicle_category_id')->where('trip_fares.zone_id', $area['zone_id'])->where('vehicle_categories.is_active', 1)->whereNull('vehicle_categories.deleted_at')->get(['vehicle_categories.name', 'vehicle_categories.id', 'vehicle_categories.type']);
        // Trucks are only for moves: rides never list them, and moves list nothing else.
        [$trucks, $types] = $types->partition(fn($t) => in_array($t->type, MOVE_VEHICLE_TYPES, true))->map(fn($g) => $g->pluck('name', 'id'));
        foreach ($pairs as [$from, $to]) {
            [$ms, $code, $b] = $this->send('POST', '/api/customer/ride/get-estimated-fare', ['pickup_coordinates' => "[{$from[1]},{$from[2]}]", 'destination_coordinates' => "[{$to[1]},{$to[2]}]", 'pickup_address' => $from[0], 'destination_address' => $to[0],
                'type' => 'ride_request', 'ride_request_type' => 'regular'], $tester, $area['zone_id']);
            $fares = collect($b['data'] ?? [])->filter(fn($f) => is_array($f) && (float)($f['estimated_fare'] ?? 0) > 0);
            $without = $types->except($fares->pluck('vehicle_category_id')->all());
            $km = (float)($fares->first()['estimated_distance'] ?? 0);
            $this->note("{$from[0]} → {$to[0]}", $code === 200 && $fares->isNotEmpty() && $without->isEmpty(), $code !== 200 ? ($b['message'] ?? 'HTTP ' . $code)
                : round($km, 1) . ' km, ' . $fares->map(fn($f) => ($types[$f['vehicle_category_id']] ?? '?') . ' ' . number_format((float)$f['estimated_fare'], 0, '.', ' '))->implode(', ') . ' FCFA' . ($without->isNotEmpty() ? '. ' . translate('No price:') . ' ' . $without->implode(', ') : ''), $ms);
        }
        if (!$pairs) {
            $this->note('Rides', false, translate('No two landmarks inside the area to try a ride between.'));
        }

        // 2b. A house move, in a truck.
        if ($trucks->isNotEmpty() && $pairs && \Modules\TripManagement\Lib\MoveSettings::enabled() && CitySettings::on('move', $area, true)) {
            [$from, $to] = $pairs[0];
            [$ms, $code, $b] = $this->send('POST', '/api/customer/ride/get-estimated-fare', ['pickup_coordinates' => "[{$from[1]},{$from[2]}]", 'destination_coordinates' => "[{$to[1]},{$to[2]}]", 'pickup_address' => $from[0], 'destination_address' => $to[0],
                'type' => 'ride_request', 'ride_request_type' => 'regular', 'service' => 'move'], $tester, $area['zone_id']);
            $fares = collect($b['data'] ?? [])->filter(fn($f) => is_array($f) && (float)($f['estimated_fare'] ?? 0) > 0);
            $without = $trucks->except($fares->pluck('vehicle_category_id')->all());
            $this->note('A house move', $code === 200 && $without->isEmpty(), $code !== 200 ? ($b['message'] ?? 'HTTP ' . $code) : ($without->isNotEmpty() ? translate('No price:') . ' ' . $without->implode(', ')
                : $fares->map(fn($f) => ($trucks[$f['vehicle_category_id']] ?? '?') . ' ' . number_format((float)$f['estimated_fare'], 0, '.', ' '))->implode(', ') . ' FCFA'), $ms);
        }

        // 3. A parcel, the way food travels too.
        $row = DB::table('parcel_fares_parcel_weights')->where('zone_id', $area['zone_id'])->first();
        if ($row && $pairs) {
            [$from, $to] = $pairs[0];
            $weight = (float)(DB::table('parcel_weights')->where('id', $row->parcel_weight_id)->value('max_weight') ?: 1);
            [$ms, $code, $b] = $this->send('POST', '/api/customer/ride/get-estimated-fare', ['pickup_coordinates' => "[{$from[1]},{$from[2]}]", 'destination_coordinates' => "[{$to[1]},{$to[2]}]", 'pickup_address' => $from[0], 'destination_address' => $to[0],
                'type' => PARCEL, 'parcel_category_id' => $row->parcel_category_id, 'parcel_weight' => $weight], $tester, $area['zone_id']);
            $fare = (float)($b['data']['estimated_fare'] ?? $b['data'][0]['estimated_fare'] ?? 0);
            $this->note('A parcel', $code === 200 && $fare > 0, $code === 200 ? number_format($fare, 0, '.', ' ') . ' FCFA' : ($b['message'] ?? 'HTTP ' . $code), $ms);
        } else {
            $this->note('A parcel', false, translate('No parcel prices in this area.'));
        }

        // 4. The place search answers without Google.
        if ($places->isNotEmpty()) {
            $name = $places->first()->name;
            $found = app(\Modules\PlaceManagement\Service\LandmarkService::class)->search($name, 5, $area);
            $this->note(translate(key: 'Searching: {name}', replace: ['name' => $name]), collect($found)->isNotEmpty(), translate(key: '{count} results', replace: ['count' => collect($found)->count()]));
        }

        // 5. An emergency finds help near by.
        $care = DB::table('places')->where('is_active', 1)->whereNull('deleted_at')->whereIn('explore_category', ['health', 'pharmacy'])->whereIn('city_id', Cities::together($area))->pluck('explore_category')->countBy();
        $this->note('An emergency', ($care['health'] ?? 0) >= 1, translate(key: '{h} hospitals or clinics, {p} pharmacies', replace: ['h' => $care['health'] ?? 0, 'p' => $care['pharmacy'] ?? 0]));

        // 6. Food, if a kitchen is in.
        if (CitySettings::on('food', $area, true)) {
            [$ms, $code, $b] = $this->send('GET', '/api/customer/stores', ['lat' => $city->latitude, 'lng' => $city->longitude], $tester, $area['zone_id']);
            $n = count($b['data']['stores'] ?? []);
            $this->note('Food and shops', $code === 200 && $n > 0, $code === 200 ? translate(key: '{count} to order from', replace: ['count' => $n]) : 'HTTP ' . $code, $ms, false);
        }

        // 7. Another city: the bus, not an error.
        $other = collect(Cities::open())->first(fn($c) => $c['id'] !== $area['id']);
        if ($other) {
            [$ms, $code, $b] = $this->send('POST', '/api/customer/ride/get-estimated-fare', ['pickup_coordinates' => "[{$city->latitude},{$city->longitude}]", 'destination_coordinates' => "[{$other['lat']},{$other['lng']}]", 'pickup_address' => $city->name, 'destination_address' => $other['name'],
                'type' => 'ride_request', 'ride_request_type' => 'regular'], $tester, $area['zone_id']);
            $this->note($city->name . ' → ' . $other['name'], ($b['response_code'] ?? '') === 'between_cities_403', $b['message'] ?? 'HTTP ' . $code, $ms);
        }

        // 8. Who would come.
        $drivers = app(\Modules\ZoneManagement\Service\CityOpening::class)->drivers(Cities::together($area));
        $this->note('Drivers', $drivers['ready'] > 0, translate(key: '{ready} approved, {online} online now', replace: $drivers), null, false);
    }

    /** Up to three rides of 1 to 12 km inside the area: between landmarks, else around the centre. */
    private function pairs($places, City $city, string $zoneId): array
    {
        $points = $places->map(fn($p) => [$p->name, $p->latitude, $p->longitude])->all();
        $centre = [$city->name, $city->latitude, $city->longitude];
        if (count($points) < 2 && Cities::inZone($zoneId, $city->latitude, $city->longitude)) {
            foreach ([[0.015, 0.01], [-0.02, 0.012], [0.01, -0.02]] as $i => [$a, $o]) {
                if (Cities::inZone($zoneId, $city->latitude + $a, $city->longitude + $o)) {
                    $points[] = [$city->name . ' ' . ($i + 1), $city->latitude + $a, $city->longitude + $o];
                }
            }
            $points[] = $centre;
        }
        $pairs = [];
        foreach ($points as $i => $a) {
            foreach (array_slice($points, $i + 1) as $b) {
                $km = Cities::km($a[1], $a[2], $b[1], $b[2]);
                if ($km >= 1 && $km <= 12 && count($pairs) < 3 && !collect($pairs)->contains(fn($p) => $p[0] === $a || $p[1] === $b)) {
                    $pairs[] = [$a, $b];
                }
            }
        }
        return $pairs;
    }

    /** One request through the whole application, as the tester. @return array{0:int,1:int,2:array} ms, status, answer */
    private function send(string $method, string $uri, array $data, User $as, ?string $zone = null): array
    {
        Auth::guard('api')->setUser($as);
        $request = Request::create($uri, $method, $data, [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_LOCALIZATION' => 'en', 'HTTP_ZONEID' => (string)$zone, 'REMOTE_ADDR' => '127.0.0.1']);
        $start = microtime(true);
        $response = app(Kernel::class)->handle($request);
        return [(int)round((microtime(true) - $start) * 1000), $response->getStatusCode(), (array)json_decode((string)$response->getContent(), true)];
    }

    private function note(string $what, bool $ok, string $text = '', ?int $ms = null, bool $needed = true): void
    {
        $this->lines[] = compact('what', 'ok', 'text', 'ms', 'needed');
    }
}
