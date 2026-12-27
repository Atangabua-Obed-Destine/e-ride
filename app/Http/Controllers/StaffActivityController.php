<?php

namespace App\Http\Controllers;

use App\StaffActivity\AdminPanel;
use App\StaffActivity\Ask;
use App\StaffActivity\Board;
use App\StaffActivity\BusPanel;
use App\StaffActivity\CompanyPanel;
use App\StaffActivity\Facts;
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
        $data = $request->validate(['panels' => 'nullable|array', 'claim_minutes' => 'required|integer|between:2,120',
            'ask' => 'nullable|boolean', 'ask_person' => 'nullable|integer|between:1,200', 'ask_day' => 'nullable|integer|between:1,5000']);
        Settings::save($data['panels'] ?? [], (int)$data['claim_minutes']);
        if (isset($data['ask_person'], $data['ask_day'])) {
            Settings::saveAsk(!empty($data['ask']), (int)$data['ask_person'], (int)$data['ask_day']);
        }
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

    // ------------------------------------------------------------ Ask E-Ride

    /** GET: the questions this person can ask. POST: a ready one ("quick"), or their own words ("question"). The route says which panel. */
    public function ask(Request $request): JsonResponse
    {
        $panel = (string)$request->route()->defaults['panel'];
        abort_unless(Settings::on($panel), 404);
        [$scope, $facts, $board, $pages] = $this->knows($panel, $request);
        if ($request->isMethod('get')) {
            return response()->json(Ask::offer($facts))->header('Cache-Control', 'no-store');
        }
        $data = $request->validate(['quick' => 'required_without:question|nullable|string|max:30', 'question' => 'required_without:quick|nullable|string|max:500',
            'before' => 'nullable|array', 'before.q' => 'nullable|string|max:500', 'before.a' => 'nullable|string|max:1000']);
        if (!empty($data['quick'])) {
            $answer = Ask::quick($scope, $facts, $data['quick']);
            abort_if($answer === null, 403);
            return response()->json($answer);
        }
        return response()->json(Ask::words($panel, $scope, $request->user(), $facts, $board, $pages, $data['question'], $data['before'] ?? []));
    }

    /** @return array{0: string, 1: array, 2: callable, 3: callable} what makes the answers differ, the facts, the lines and the pages of this person */
    private function knows(string $panel, Request $request): array
    {
        $a = $request->attributes;
        $who = $request->user();
        switch ($panel) {
            case 'store':
                [$store, $staff] = [$a->get('partnerStore'), $a->get('partnerStaff')];
                return ['store:' . $store->id . ':' . ($staff ? substr(sha1(json_encode([$staff->role, $staff->permissions])), 0, 10) : 'owner'), Facts::store($store, $staff),
                    fn() => StorePanel::answer($who, $store, $staff, null, false), fn() => Facts::storePages($store, $staff)];
            case 'hotel':
                [$hotel, $staff] = [$a->get('hotel'), $a->get('hotelStaff')];
                return ['hotel:' . $hotel->id . ':' . ($staff?->role ?? 'owner'), Facts::hotel($hotel, $staff), fn() => HotelPanel::answer($who, $hotel, $staff, null, false), fn() => Facts::hotelPages($hotel, $staff)];
            case 'bus':
                [$agency, $staff] = [$a->get('busAgency'), $a->get('busStaff')];
                return ['bus:' . $agency->id . ':' . ($staff?->role ?? 'owner'), Facts::bus($agency, $staff), fn() => BusPanel::answer($who, $agency, $staff, null, false), fn() => Facts::busPages($agency, $staff)];
            case 'company':
                [$company, $staff, $branches] = [$a->get('busCompany'), $a->get('busCompanyStaff'), $a->get('busBranches')];
                return ['company:' . $company->id . ':' . ($staff?->role ?? 'owner') . ':' . substr(sha1($branches->pluck('id')->sort()->implode(',')), 0, 12), Facts::company($company, $staff, $branches),
                    fn() => CompanyPanel::answer($who, $company, $staff, $branches, null, false), fn() => Facts::companyPages($staff)];
        }
        return ['admin:' . AdminCity::key() . ':' . $who->id, Facts::admin(), fn() => AdminPanel::answer($who, null, false), fn() => Facts::adminPages()];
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
