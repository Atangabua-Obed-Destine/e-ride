<?php

namespace App\Http\Controllers;

use App\StaffActivity\AdminPanel;
use App\StaffActivity\Board;
use App\StaffActivity\BusPanel;
use App\StaffActivity\CompanyPanel;
use App\StaffActivity\HotelPanel;
use App\StaffActivity\Settings;
use App\StaffActivity\StorePanel;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Modules\ZoneManagement\Lib\AdminCity;

/** The activity button: one address per panel to read it, one to say "I'm on it", and its settings. */
class StaffActivityController extends Controller
{
    // ------------------------------------------------------------ admin

    public function admin(Request $request): JsonResponse
    {
        return $this->say('admin', fn() => AdminPanel::answer($request->user(), $this->seen($request), $request->boolean('fresh')));
    }

    public function adminClaim(Request $request): JsonResponse
    {
        return $this->claim('admin', 'admin', $request);
    }

    public function settings(): View
    {
        return view('adminmodule::staff-activity');
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        abort_if(AdminCity::isManager(), 403);
        $data = $request->validate(['panels' => 'nullable|array', 'claim_minutes' => 'required|integer|between:2,120']);
        Settings::save($data['panels'] ?? [], (int)$data['claim_minutes']);
        Toastr::success(translate('Saved'));
        return back();
    }

    // ------------------------------------------------------------ restaurants and shops

    public function store(Request $request): JsonResponse
    {
        return $this->say('store', fn() => StorePanel::answer($request->user(), $request->attributes->get('partnerStore'), $request->attributes->get('partnerStaff'), $this->seen($request), $request->boolean('fresh')));
    }

    public function storeClaim(Request $request): JsonResponse
    {
        return $this->claim('store', StorePanel::scope($request->attributes->get('partnerStore')), $request);
    }

    // ------------------------------------------------------------ hotels

    public function hotel(Request $request): JsonResponse
    {
        return $this->say('hotel', fn() => HotelPanel::answer($request->user(), $request->attributes->get('hotel'), $request->attributes->get('hotelStaff'), $this->seen($request), $request->boolean('fresh')));
    }

    public function hotelClaim(Request $request): JsonResponse
    {
        return $this->claim('hotel', 'hotel:' . $request->attributes->get('hotel')->id, $request);
    }

    // ------------------------------------------------------------ bus agencies and their head office

    public function bus(Request $request): JsonResponse
    {
        return $this->say('bus', fn() => BusPanel::answer($request->user(), $request->attributes->get('busAgency'), $request->attributes->get('busStaff'), $this->seen($request), $request->boolean('fresh')));
    }

    public function busClaim(Request $request): JsonResponse
    {
        return $this->claim('bus', BusPanel::scope($request->attributes->get('busAgency')), $request);
    }

    public function company(Request $request): JsonResponse
    {
        return $this->say('company', fn() => CompanyPanel::answer($request->user(), $request->attributes->get('busCompany'), $request->attributes->get('busCompanyStaff'), $request->attributes->get('busBranches'), $this->seen($request), $request->boolean('fresh')));
    }

    public function companyClaim(Request $request): JsonResponse
    {
        return $this->claim('company', CompanyPanel::scope($request->attributes->get('busCompany')), $request);
    }

    // ------------------------------------------------------------ inside

    private function say(string $panel, callable $read): JsonResponse
    {
        // Switched off while pages are open: they put the button away.
        $answer = Settings::on($panel) ? $read() : ['off' => true];
        return response()->json($answer)->header('Cache-Control', 'no-store');
    }

    private function claim(string $panel, string $scope, Request $request): JsonResponse
    {
        abort_unless(Settings::on($panel), 404);
        $data = $request->validate(['item' => ['required', 'string', 'max:120', 'regex:/^[a-z_]+:[A-Za-z0-9:_-]+$/'], 'on' => 'required|boolean', 'over' => 'nullable|boolean']);
        $done = Board::claim($scope, $data['item'], $request->user(), $request->boolean('on'), $request->boolean('over'));
        return response()->json($done + ['message' => $done['ok'] ? null : translate(key: '{name} is already on it.', replace: ['name' => $done['by']])], $done['ok'] ? 200 : 409);
    }

    private function seen(Request $request): ?string
    {
        $v = $request->query('v');
        return is_string($v) && $v !== '' ? substr($v, 0, 40) : null;
    }
}
