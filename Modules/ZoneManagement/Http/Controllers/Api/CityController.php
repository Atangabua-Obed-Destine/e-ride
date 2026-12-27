<?php

namespace Modules\ZoneManagement\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\UserManagement\Service\DriverPresence;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;
use Modules\ZoneManagement\Lib\CityCounts;
use Modules\ZoneManagement\Lib\Looking;
use Modules\ZoneManagement\Lib\RideArea;
use Modules\ZoneManagement\Service\CityService;

/** The person's city, for both apps: what is open there, what is not yet, and the waiting list. */
class CityController extends Controller
{
    public function __construct(protected CityService $cities)
    {
    }

    /** ?lat=&lng= (or ?city=): without a sign-in too, for the first screen. */
    public function show(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['lat' => 'nullable|numeric|between:-90,90', 'lng' => 'nullable|numeric|between:-180,180', 'city' => 'nullable|integer']);
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $user = auth('api')->user();
        $lat = $request->filled('lat') ? (float)$request->query('lat') : null;
        $lng = $request->filled('lng') ? (float)$request->query('lng') : null;
        $city = Looking::asked($request) ?? ($lat !== null && $lng !== null ? Cities::at($lat, $lng) : Cities::forRequest($request));
        $out = $this->cities->describe($city, $user, $this->lang($request), $lat, $lng);
        if ($user?->user_type === DRIVER) {
            $out += $this->driver((string)$user->id, $city);
        }
        return response()->json(responseFormatter(DEFAULT_200, $out));
    }

    /**
     * Every city, the open ones first: to look at another one, or to say where one lives.
     * ?for=explore|homes|jobs|food: to choose where to look, with how much there is in each.
     */
    public function index(Request $request): JsonResponse
    {
        $lang = $this->lang($request);
        $for = $request->query('for');
        if (is_string($for) && in_array($for, Looking::WHAT, true)) {
            $home = Cities::forRequest($request);
            return response()->json(responseFormatter(DEFAULT_200, [
                'enabled' => Looking::allowed($for),
                'home' => RideArea::city($home),
                'cities' => Looking::allowed($for) ? CityCounts::picker($for, $home, RideArea::tester(auth('api')->user())) : [],
            ]));
        }
        $rank = [City::OPEN => 0, City::PAUSED => 1, City::SOON => 2];
        $list = collect(Cities::all())->map(fn($c) => [
            'id' => $c['id'], 'name' => Cities::label($c, $lang), 'status' => isset($rank[$c['status']]) ? $c['status'] : City::LISTED,
            'region' => $c['region'], 'latitude' => $c['lat'], 'longitude' => $c['lng'],
        ])->sortBy(fn($c) => ($rank[$c['status']] ?? 3) . \Illuminate\Support\Str::ascii($c['name']))->values();
        return response()->json(responseFormatter(DEFAULT_200, ['cities' => $list]));
    }

    /** "Tell me when E-Ride opens here", on or off. */
    public function wait(Request $request, int $city): JsonResponse
    {
        $row = Cities::get($city);
        if (!$row) {
            return response()->json(responseFormatter(DEFAULT_404), 404);
        }
        $on = $this->cities->wait($row, $request->user(), $request->boolean('on', true));
        return response()->json(responseFormatter(DEFAULT_200, ['waiting' => $on, 'city' => Cities::label($row, $this->lang($request))]));
    }

    /** A driver's papers for a city that asks for its own. */
    public function papers(Request $request, int $city): JsonResponse
    {
        $row = Cities::area(Cities::get($city));
        $asked = $row['papers'] ?? [];
        if (!$asked || $request->user()->user_type !== DRIVER) {
            return response()->json(responseFormatter(DEFAULT_404), 404);
        }
        $driver = (string)$request->user()->id;
        $papers = json_decode((string)DB::table('driver_city_permits')->where('driver_id', $driver)->where('city_id', $row['id'])->value('papers'), true) ?: [];
        $rules = $names = [];
        foreach ($asked as $p) {
            $need = ($p['required'] ?? true) && !isset($papers[$p['key']]);
            $rules['files.' . $p['key']] = ($need ? 'required' : 'nullable') . '|file|mimes:jpg,jpeg,png,webp,pdf|max:8192';
            $rules['numbers.' . $p['key']] = 'nullable|string|max:60';
            $names['files.' . $p['key']] = $p['name'] ?? $p['key'];
        }
        $validator = Validator::make($request->all(), $rules, [], $names);
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        foreach ($asked as $p) {
            if ($file = $request->file('files.' . $p['key'])) {
                // Private, like identity papers: only head office and that city's staff open them.
                $papers[$p['key']] = ['file' => $file->store('driver-papers/' . $driver, 'local'), 'number' => $request->input('numbers.' . $p['key']), 'at' => now()->toDateTimeString()];
            }
        }
        DB::table('driver_city_permits')->updateOrInsert(['driver_id' => $driver, 'city_id' => $row['id']],
            ['status' => 'waiting', 'papers' => json_encode($papers), 'note' => null, 'decided_by' => null, 'decided_at' => null, 'updated_at' => now(), 'created_at' => now()]);
        \Modules\AdminModule\Entities\AdminNotification::create(['model' => 'driver_permit', 'model_id' => $driver, 'message' => 'Driver papers for ' . $row['name'] . ' to check', 'city_id' => $row['id']]);
        return response()->json(responseFormatter(DEFAULT_STORE_200, $this->driver($driver, $row)));
    }

    private function driver(string $id, ?array $city): array
    {
        $area = Cities::area($city);
        $permit = $area ? DB::table('driver_city_permits')->where('driver_id', $id)->where('city_id', $area['id'])->first(['status', 'note', 'valid_until']) : null;
        $home = Cities::get(DB::table('driver_details')->where('user_id', $id)->value('home_city_id'));
        return ['driver' => [
            'may_work' => $area === null || !$area['zone_id'] || DriverPresence::mayWork($id, $area['zone_id']),
            'asks_papers' => $area !== null && CitySettings::get('visiting_drivers', $area, 'allowed') === 'approval',
            'papers' => $area['papers'] ?? [],
            'permit' => $permit ? ['status' => $permit->status, 'note' => $permit->note, 'valid_until' => $permit->valid_until] : null,
            'home_city' => $home ? Cities::label($home) : null,
        ]];
    }

    private function lang(Request $request): string
    {
        return $request->header('X-Localization') === 'fr' ? 'fr' : 'en';
    }
}
