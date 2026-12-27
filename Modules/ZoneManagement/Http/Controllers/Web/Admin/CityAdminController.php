<?php

namespace Modules\ZoneManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\PlaceManagement\Service\OpenMapImport;
use Modules\UserManagement\Entities\User;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\AdminCity;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;
use Modules\ZoneManagement\Lib\Looking;
use Modules\ZoneManagement\Service\CityBroadcast;
use Modules\ZoneManagement\Service\CityOpening;
use Modules\ZoneManagement\Service\CityPulse;
use Modules\ZoneManagement\Service\CityTagger;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Cities: how each one does, opening the next one step by step, its own settings, and drivers' papers for it. */
class CityAdminController extends Controller
{
    public function __construct(protected CityOpening $opening, protected CityPulse $pulse)
    {
    }

    /** The picker in the top bar: look at one city, or all of them again. */
    public function pick(Request $request): RedirectResponse
    {
        $id = (int)$request->input('city');
        $allowed = array_column(AdminCity::choices($request->user()), 'id');
        $request->session()->put(AdminCity::PICKED, in_array($id, $allowed, true) ? $id : null);
        // Back to the same list, from its first page and without the filters of another city.
        $back = strtok(url()->previous(), '?') ?: route('admin.dashboard');
        return redirect()->to(str_contains($back, '/admin') ? $back : route('admin.dashboard'));
    }

    public function index(Request $request): View|StreamedResponse
    {
        $days = in_array((int)$request->query('days'), [1, 7, 30, 90], true) ? (int)$request->query('days') : 7;
        $mine = AdminCity::isManager() ? AdminCity::cityIdsOf($request->user()) : null;
        $rows = $this->pulse->rows($mine, $days);
        if ($request->query('export') === 'csv') {
            return $this->csv($rows, $days);
        }
        $others = $mine === null ? collect(Cities::all())->filter(fn($c) => $c['area_id'] === $c['id'] && !$rows->contains('id', $c['id']))->sortBy('name')->values() : collect();
        return view('zonemanagement::admin.city.index', compact('rows', 'days', 'others') + ['look' => Looking::switches(), 'head' => !AdminCity::isManager(), 'permits' => $this->permits()->where('p.status', 'waiting')->count()]);
    }

    public function show(City $city): View|RedirectResponse
    {
        if ($city->parent_id) {
            return redirect()->route('admin.cities.show', ['city' => $city->parent_id]);
        }
        $row = Cities::get($city->id);
        abort_if(AdminCity::isManager() && !in_array($city->id, AdminCity::ids() ?? [], true), 404);
        return view('zonemanagement::admin.city.show', [
            'city' => $city, 'row' => $row, 'steps' => $this->opening->steps($city), 'gaps' => $this->pulse->gaps($row),
            'numbers' => $this->pulse->rows([$city->id], 7)->first(), 'parts' => $city->parts()->orderBy('name')->get(),
            'others' => City::whereNull('parent_id')->whereNotNull('zone_id')->where('id', '!=', $city->id)->orderBy('name')->get(['id', 'name']),
            'near' => City::whereNull('parent_id')->where('id', '!=', $city->id)->whereDoesntHave('parts')->whereNull('zone_id')->get()->filter(fn($c) => Cities::km($c->latitude, $c->longitude, $city->latitude, $city->longitude) < 45)->sortBy('name')->values(),
            'head' => auth()->user()->user_type === 'super-admin',
        ]);
    }

    /** What customers may look at in another city. For all cities, so head office only. */
    public function look(Request $request): RedirectResponse
    {
        abort_if(AdminCity::isManager(), 403);
        foreach (Looking::WHAT as $what) {
            updateBusinessSetting(keyName: 'look_' . $what, settingType: Looking::SETTINGS, value: $request->boolean($what) ? '1' : '0');
        }
        \App\Lib\BusinessSettingCache::flush();
        Toastr::success(translate('Saved. The apps follow within a few minutes.'));
        return redirect()->to(route('admin.cities.index') . '#look');
    }

    /** A town E-Ride does not know yet. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => 'required|string|max:80', 'latitude' => 'required|numeric|between:1.5,13.5', 'longitude' => 'required|numeric|between:8,16.5', 'region' => ['required', Rule::in(array_keys(\Modules\BusManagement\Lib\CameroonRegions::REGIONS))]]);
        if ($known = Cities::exact($data['name'])) {
            Toastr::error(translate(key: '{city} is already in the list.', replace: ['city' => $known['name']]));
            return redirect()->route('admin.cities.show', ['city' => $known['id']]);
        }
        $city = City::create($data + ['slug' => Str::slug($data['name']), 'reach_km' => 8, 'status' => City::LISTED]);
        app(CityTagger::class)->run();
        Toastr::success(translate('City added'));
        return redirect()->route('admin.cities.show', ['city' => $city->id]);
    }

    public function status(Request $request, City $city): RedirectResponse
    {
        abort_unless(auth()->user()->user_type === 'super-admin', 403);
        $data = $request->validate(['to' => ['required', Rule::in(City::STATUSES)]]);
        return $this->try(function () use ($city, $data) {
            $city = $this->opening->move($city, $data['to'], $this->me());
            return match ($city->status) {
                City::OPEN => translate(key: 'E-Ride is open in {city}. People who waited are being told.', replace: ['city' => $city->name]),
                City::PAUSED => translate(key: 'New bookings are paused in {city}. Trips under way finish.', replace: ['city' => $city->name]),
                City::SOON => translate(key: '{city} is announced: people there can ask to be told.', replace: ['city' => $city->name]),
                default => translate('Saved'),
            };
        });
    }

    public function area(Request $request, City $city): RedirectResponse
    {
        $data = $request->validate(['km' => 'required|numeric|between:2,20']);
        return $this->try(function () use ($city, $data) {
            $this->opening->makeArea($city, (float)$data['km']);
            return translate('Area made. Check it on the map (Zones), and move its corners where needed.');
        });
    }

    public function fares(Request $request, City $city): RedirectResponse
    {
        $data = $request->validate(['from' => 'required|integer|exists:cities,id', 'percent' => 'nullable|numeric|between:-50,100']);
        return $this->try(function () use ($city, $data) {
            $done = $this->opening->copyFares($city, City::findOrFail($data['from']), (float)($data['percent'] ?? 0));
            return $done['vehicles'] + $done['parcels'] ? translate(key: '{vehicles} vehicle prices and {parcels} parcel prices copied. Check them on the fare pages.', replace: $done) : translate('This city already has its prices.');
        });
    }

    /** What a person confirms: the authorisation, and what the town asks of drivers. */
    public function say(Request $request, City $city, string $step): RedirectResponse
    {
        abort_unless(in_array($step, CityOpening::SAID, true), 404);
        $data = $request->validate(['note' => 'required_without:undo|nullable|string|max:300']);
        $this->opening->say($city, $step, $request->boolean('undo') ? null : $data['note'], $this->me());
        Toastr::success(translate('Saved'));
        return back();
    }

    public function rehearse(City $city): RedirectResponse
    {
        $said = $city->checklist ?? [];
        $said['test'] = ['asked' => now()->toDateTimeString()] + ($said['test'] ?? []);
        $said['test']['asked'] = now()->toDateTimeString();
        $city->update(['checklist' => $said]);
        Toastr::success(translate('The rehearsal starts within a few seconds. This page shows the result in about a minute.'));
        return redirect()->to(route('admin.cities.show', ['city' => $city->id]) . '#rehearsal');
    }

    public function settings(Request $request, City $city): RedirectResponse
    {
        $data = $request->validate([
            'name_fr' => 'nullable|string|max:80', 'aliases' => 'nullable|string|max:500', 'reach_km' => 'nullable|numeric|between:2,40', 'route_factor' => 'nullable|numeric|between:1,2.5', 'speed_kmh' => 'nullable|numeric|between:5,90',
            'search_km' => 'nullable|numeric|between:1,40', 'search_first_km' => 'nullable|numeric|between:0.5,10', 'completion_radius_m' => 'nullable|integer|between:20,5000', 'food_max_km' => 'nullable|numeric|between:1,40',
            'explore_km' => 'nullable|numeric|between:1,50', 'support_phone' => 'nullable|string|max:30', 'support_whatsapp' => 'nullable|string|max:30', 'emergency_note' => 'nullable|string|max:500', 'neighbourhoods' => 'nullable|string|max:4000',
            'landmark' => 'nullable|string|max:120', 'visiting_drivers' => ['nullable', Rule::in(['allowed', 'approval'])], 'driver_target' => 'nullable|integer|between:1,5000',
            'services' => 'nullable|array', 'services.*' => Rule::in(CitySettings::SERVICES), 'parts' => 'nullable|array', 'parts.*' => 'integer|exists:cities,id',
            'paper_name' => 'nullable|array|max:8', 'paper_name.*' => 'nullable|string|max:80',
        ]);
        $settings = $city->settings ?? [];
        foreach (array_merge(array_keys(CitySettings::KEYS), ['driver_target']) as $key) {
            $value = $data[$key] ?? null;
            $settings[$key] = is_numeric($value) && !str_starts_with((string)$value, '+') && !str_contains($key, 'support') ? $value + 0 : $value;
        }
        $old = collect($city->driver_papers ?? [])->keyBy('name');
        $papers = collect($data['paper_name'] ?? [])->map(fn($n) => trim((string)$n))->filter()->unique()->map(fn($n) => $old[$n] ?? ['key' => Str::limit(Str::slug($n, '_'), 40, '') ?: 'paper', 'name' => $n, 'required' => true])->values()->all();
        $city->update([
            'name_fr' => $data['name_fr'] ?? null, 'aliases' => collect(preg_split('/[\r\n,]+/', (string)($data['aliases'] ?? '')))->map(fn($a) => trim($a))->filter()->values()->all(),
            'reach_km' => $data['reach_km'] ?? $city->reach_km, 'route_factor' => $data['route_factor'] ?? null, 'speed_kmh' => $data['speed_kmh'] ?? null,
            'settings' => array_filter($settings, fn($v) => $v !== null && $v !== ''), 'driver_papers' => $papers ?: null,
            // Only what is off is written: a service added later is on.
            'services' => collect(CitySettings::SERVICES)->reject(fn($s) => in_array($s, $data['services'] ?? [], true))->mapWithKeys(fn($s) => [$s => false])->all() ?: null,
        ]);
        $parts = collect($data['parts'] ?? [])->map(fn($id) => (int)$id)->reject(fn($id) => $id === $city->id);
        if ($request->has('parts_shown')) {
            City::where('parent_id', $city->id)->whereNotIn('id', $parts)->get()->each->update(['parent_id' => null]);
            City::whereIn('id', $parts)->whereNull('zone_id')->whereDoesntHave('parts')->get()->each->update(['parent_id' => $city->id]);
        }
        app(CityTagger::class)->run();
        Toastr::success(translate('Saved'));
        return back();
    }

    // ------------------------------------------------------------- the places people name

    public function map(Request $request, City $city, OpenMapImport $import): View
    {
        $found = $import->find(Cities::get($city->id), $request->boolean('again'));
        return view('zonemanagement::admin.city.landmarks', ['city' => $city] + $found);
    }

    public function addPlaces(Request $request, City $city, OpenMapImport $import): RedirectResponse
    {
        // One field with every choice: hundreds of checkboxes would pass PHP's limit on fields.
        $data = $request->validate(['chosen' => 'required|json', 'names' => 'nullable|json']);
        $done = $import->add(Cities::get($city->id), array_map('strval', (array)json_decode($data['chosen'], true)), (array)json_decode($data['names'] ?? '[]', true));
        Toastr::success(translate(key: '{landmarks} landmarks added, and {places} hospitals, clinics and pharmacies.', replace: $done));
        return redirect()->route('admin.cities.show', ['city' => $city->id]);
    }

    // ------------------------------------------------------------- drivers' papers

    public function papers(Request $request): View
    {
        $status = in_array($request->query('status'), ['waiting', 'approved', 'refused'], true) ? $request->query('status') : 'waiting';
        $rows = $this->permits()->where('p.status', $status)->orderByDesc('p.updated_at')->paginate(30)->withQueryString();
        return view('zonemanagement::admin.city.papers', compact('rows', 'status'));
    }

    public function paper(int $permit, string $key): StreamedResponse
    {
        $row = $this->permits()->where('p.id', $permit)->first();
        $file = $row ? (json_decode((string)$row->papers, true)[$key]['file'] ?? null) : null;
        abort_unless($file && Storage::disk('local')->exists($file), 404);
        return Storage::disk('local')->response($file, null, ['Cache-Control' => 'private, no-store']);
    }

    public function decide(Request $request, int $permit): RedirectResponse
    {
        $data = $request->validate(['decision' => 'required|in:approved,refused', 'note' => 'required_if:decision,refused|nullable|string|max:300', 'valid_until' => 'nullable|date|after:today']);
        $row = $this->permits()->where('p.id', $permit)->first();
        abort_unless($row, 404);
        DB::table('driver_city_permits')->where('id', $permit)->update(['status' => $data['decision'], 'note' => $data['note'] ?? null, 'valid_until' => $data['valid_until'] ?? null, 'decided_by' => auth()->id(), 'decided_at' => now(), 'updated_at' => now()]);
        $city = Cities::get($row->city_id);
        \App\Lib\AfterAnswer::run(fn() => CityBroadcast::people(DB::table('users')->where('id', $row->driver_id), fn($lang) => $data['decision'] === 'approved'
            ? [translate(key: 'You can work in {city}', replace: ['city' => Cities::label($city, (string)$lang)], locale: $lang), translate(key: 'Your papers are accepted. Go online when you are there.', locale: $lang)]
            : [translate(key: 'Your papers for {city}', replace: ['city' => Cities::label($city, (string)$lang)], locale: $lang), translate(key: 'They were not accepted: {why}', replace: ['why' => $data['note']], locale: $lang)], 'driver_permit'));
        Toastr::success(translate('Saved. The driver was told.'));
        return back();
    }

    private function permits()
    {
        return AdminCity::where(DB::table('driver_city_permits as p')->join('users as u', 'u.id', '=', 'p.driver_id')->join('cities as c', 'c.id', '=', 'p.city_id')
            ->select(['p.*', 'u.first_name', 'u.last_name', 'u.phone', 'c.name as city']), 'p.city_id');
    }

    private function try(callable $work): RedirectResponse
    {
        try {
            Toastr::success($work());
        } catch (RuntimeException $e) {
            Toastr::error($e->getMessage());
            return back()->withErrors(['city' => $e->getMessage()]);
        }
        return back();
    }

    private function me(): string
    {
        return trim(auth()->user()->first_name . ' ' . auth()->user()->last_name);
    }

    private function csv($rows, int $days): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['City', 'State', 'Requests', 'Got a driver %', 'Done', 'Typical wait (seconds)', 'Fares (FCFA)', 'E-Ride commission (FCFA)', 'Riders in 30 days', 'Came back %', 'No driver found', 'Asked where not open', 'Customers', 'Drivers ready', 'Drivers seen this week', 'Drivers online', 'Partners', 'People waiting', 'Drivers waiting'], escape: '\\');
            foreach ($rows as $r) {
                fputcsv($out, [$r['name'], $r['status'], $r['asked'], $r['served'], $r['done'], $r['wait'], $r['money'], $r['earned'], $r['riders'], $r['back'], $r['no_driver'], $r['not_open'], $r['customers'], $r['drivers']['ready'], $r['drivers']['seen'], $r['drivers']['online'], $r['partners'], $r['waiting'], $r['waiting_drivers']], escape: '\\');
            }
            fclose($out);
        }, 'cities-' . $days . '-days-' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
