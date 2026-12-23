<?php

namespace Modules\PlaceManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Modules\PlaceManagement\Entities\Place;
use Modules\PlaceManagement\Service\Interfaces\PlaceServiceInterface;
use Modules\ZoneManagement\Lib\Cities;

/**
 * Admin: this week's on-duty pharmacies (pharmacie de garde), from the
 * official rota. Entries carry their dates and drop out of the app on their
 * own when the dates pass, so a list nobody updated never shows.
 */
class OnDutyController extends Controller
{
    public function __construct(protected PlaceServiceInterface $places)
    {
    }

    public function index(Request $request): View
    {
        // One city at a time: each has its own rota.
        $counts = Place::where('explore_category', 'pharmacy')->where('is_active', 1)->selectRaw('city_id, count(*) n')->groupBy('city_id')->pluck('n', 'city_id');
        $cities = collect(Cities::all())->filter(fn($c) => $c['area_id'] === $c['id'] && (array_sum(array_map(fn($id) => (int)($counts[$id] ?? 0), Cities::together($c))) || $c['status'] === 'open'))->values();
        $city = Cities::area(Cities::get($request->query('city'))) ?? $cities->first();
        $pharmacies = Place::where('explore_category', 'pharmacy')->where('is_active', 1)->when($city, fn($q) => $q->whereIn('city_id', Cities::together($city)))->orderBy('name')->get();
        $current = $pharmacies->filter(fn(Place $p) => $p->isOnDuty());
        // Default range: today to the coming Sunday night, how rotas usually run.
        $from = now()->toDateString();
        $until = now()->endOfWeek()->toDateString();
        return view('placemanagement::admin.places.on-duty', compact('pharmacies', 'current', 'from', 'until', 'cities', 'city'));
    }

    public function save(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'place_ids' => 'nullable|array',
            'place_ids.*' => 'uuid',
            'city' => 'nullable|integer|exists:cities,id',
            'from' => 'required|date',
            'until' => 'required|date|after_or_equal:from',
        ]);
        $count = $this->places->setOnDuty($data['place_ids'] ?? [], $data['from'], $data['until'], Cities::get($data['city'] ?? null));
        Toastr::success($count
            ? translate('On-duty pharmacies saved') . ': ' . $count
            : translate('On-duty list cleared'));
        return back();
    }
}
