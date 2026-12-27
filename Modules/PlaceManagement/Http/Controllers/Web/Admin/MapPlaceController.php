<?php

namespace Modules\PlaceManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Modules\PlaceManagement\Entities\Place;
use Modules\PlaceManagement\Entities\PlaceCategory;
use Modules\PlaceManagement\Service\OpenMapImport;
use Modules\ZoneManagement\Lib\AdminCity;
use Modules\ZoneManagement\Lib\Cities;

/**
 * Hotels, pharmacies, hospitals, sights... brought from OpenStreetMap. Somebody at E-Ride looks at
 * them and says yes or no; only then customers see them, marked as not verified by E-Ride.
 */
class MapPlaceController extends Controller
{
    private const PER_PAGE = 100;

    public function index(Request $request): View
    {
        $state = in_array($request->query('state'), ['waiting', 'shown', 'refused'], true) ? $request->query('state') : 'waiting';
        $of = fn(string $state) => Place::where('source', OpenMapImport::SOURCE)->when($state === 'shown', fn($q) => $q->where('is_active', 1)->whereNull('check_state'), fn($q) => $q->where('check_state', $state));
        $byCity = $of($state)->selectRaw('city_id, COUNT(*) as n')->groupBy('city_id')->pluck('n', 'city_id');
        // Every main city this person works on; those with something first.
        $cities = collect(Cities::all())->filter(fn($c) => $c['area_id'] === $c['id'] && (AdminCity::ids() === null || in_array($c['id'], AdminCity::ids(), true)))
            ->map(fn($c) => ['id' => $c['id'], 'name' => Cities::label($c), 'n' => collect(Cities::together($c))->sum(fn($id) => (int)($byCity[$id] ?? 0))])
            ->sort(fn($a, $b) => [$b['n'], $a['name']] <=> [$a['n'], $b['name']])->values();
        $asked = $request->query('city');
        $city = $cities->firstWhere('id', is_scalar($asked) ? (int)$asked : 0) ?? $cities->first();
        $ids = $city ? Cities::together(Cities::get($city['id'])) : [];
        $kinds = $of($state)->whereIn('city_id', $ids)->selectRaw('explore_category, COUNT(*) as n')->groupBy('explore_category')->pluck('n', 'explore_category');
        $categories = PlaceCategory::orderBy('sort')->orderBy('name')->get();
        $kind = $kinds->has((string)$request->query('kind')) ? (string)$request->query('kind') : 'all';
        $search = trim((string)$request->query('search', ''));
        $places = $of($state)->whereIn('city_id', $ids)
            ->when($kind !== 'all', fn($q) => $q->where('explore_category', $kind))
            ->when($search !== '', fn($q) => $q->where(fn($w) => $w->where('name', 'like', "%$search%")->orWhere('address', 'like', "%$search%")))
            // Those with a phone first: they are the easiest to check.
            ->orderBy('explore_category')->orderByRaw('phone IS NULL')->orderBy('name')
            ->paginate(self::PER_PAGE)->withQueryString();
        return view('placemanagement::admin.places.from-map', compact('state', 'cities', 'city', 'kinds', 'kind', 'categories', 'places', 'search'));
    }

    /** Reads the map of a city (again): only what E-Ride does not have yet is brought. */
    public function draw(Request $request, OpenMapImport $import): RedirectResponse
    {
        $request->validate(['city' => 'required|integer']);
        $city = Cities::area(Cities::get((int)$request->input('city')));
        abort_unless($city && (AdminCity::ids() === null || in_array($city['id'], AdminCity::ids(), true)), 404);
        @set_time_limit(180);
        $done = $import->draw($city);
        if ($done['error']) {
            Toastr::error($done['error']);
        } elseif (!$done['added']) {
            Toastr::info(translate('Nothing new on the map: all of it is already in E-Ride.'));
        } else {
            Toastr::success(translate(key: '{count} places to check in {city}', replace: ['count' => array_sum($done['added']), 'city' => Cities::label($city)]));
        }
        return redirect()->route('admin.place.from-map', ['city' => $city['id']]);
    }

    /** Yes or no to the ticked ones; a corrected name is kept. */
    public function decide(Request $request): RedirectResponse
    {
        // One field with every choice: hundreds of boxes would pass PHP's limit on fields.
        $data = $request->validate(['chosen' => 'required|json', 'names' => 'nullable|json', 'decision' => 'required|in:show,refuse,wait']);
        $ids = array_slice(array_filter((array)json_decode($data['chosen'], true), 'is_string'), 0, 500);
        $names = (array)json_decode($data['names'] ?? '[]', true);
        $n = 0;
        foreach (Place::where('source', OpenMapImport::SOURCE)->whereIn('id', $ids)->get() as $place) {
            $name = is_string($names[$place->id] ?? null) ? trim(preg_replace('/\s+/u', ' ', strip_tags($names[$place->id]))) : '';
            $name !== '' && $place->name = mb_substr($name, 0, 120);
            $place->is_active = $data['decision'] === 'show';
            $place->check_state = ['show' => null, 'refuse' => 'refused', 'wait' => 'waiting'][$data['decision']];
            $place->save();
            $n++;
        }
        match (true) {
            $n === 0 => Toastr::warning(translate('Tick at least one place.')),
            $data['decision'] === 'show' => Toastr::success(translate(key: '{count} places now show in Explore, marked as not verified by E-Ride.', replace: ['count' => $n])),
            $data['decision'] === 'refuse' => Toastr::success(translate(key: '{count} places refused. They will not be brought again.', replace: ['count' => $n])),
            default => Toastr::success(translate(key: '{count} places are waiting to be checked again.', replace: ['count' => $n])),
        };
        return back();
    }
}
