<?php

namespace Modules\BusManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusBooking;
use Modules\BusManagement\Entities\BusDeparture;
use Modules\BusManagement\Entities\BusStaff;
use Modules\BusManagement\Entities\BusStatement;
use Modules\BusManagement\Lib\BusSettings;
use Modules\BusManagement\Service\AgencyService;
use Modules\BusManagement\Service\StatementService;
use Modules\PlaceManagement\Service\Interfaces\PlaceServiceInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** E-Ride admin: find bus agencies on Google, verify them, open their portal, set E-Ride's rates and the bus settings. */
class BusAdminController extends Controller
{
    public function __construct(protected AgencyService $agencies, protected PlaceServiceInterface $places)
    {
    }

    public function index(Request $request): View
    {
        $companies = \Modules\BusManagement\Entities\BusCompany::withCount('branches')->orderBy('name')->get();
        $agencies = BusAgency::with('company')->withCount(['staff', 'vehicles'])->orderByRaw("FIELD(status, 'checking', 'setup', 'live', 'paused')")->orderBy('name')->get();
        $monthStart = now()->startOfMonth();
        $appTickets = BusBooking::where('source', BusBooking::APP)->where('status', BusBooking::PAID)->where('paid_at', '>=', $monthStart)
            ->selectRaw('agency_id, count(*) as n')->groupBy('agency_id')->pluck('n', 'agency_id');
        $openDepartures = BusDeparture::whereIn('status', BusDeparture::OPEN)->where('date', '>=', today())->whereNotNull('vehicle_id')
            ->selectRaw('agency_id, count(*) as n')->groupBy('agency_id')->pluck('n', 'agency_id');
        // A Google search costs money: it only runs when the admin asks.
        $lat = (float)$request->query('latitude', \Modules\ZoneManagement\Lib\AdminCity::centre()[0]);
        $lng = (float)$request->query('longitude', \Modules\ZoneManagement\Lib\AdminCity::centre()[1]);
        $google = $request->boolean('load') ? $this->places->googlePreview($lat, $lng, 'bus') : false;
        $known = $agencies->pluck('id', 'google_place_id');
        $settings = BusSettings::all();
        $owed = BusStatement::where('status', BusStatement::DUE)->selectRaw('agency_id, sum(total) as total, min(due_on) as due_on')
            ->groupBy('agency_id')->get()->keyBy('agency_id');
        $web = BusSettings::web();
        $wa = \Modules\Gateways\Services\WhatsAppCloud::settings();
        $messages = \Modules\BusManagement\Entities\BusMessage::where('created_at', '>=', now()->subDays(30))
            ->selectRaw('channel, status, count(*) as n')->groupBy('channel', 'status')->get();
        $webBookings = BusBooking::where('via', BusBooking::WEB)->where('created_at', '>=', $monthStart)->count();
        return view('busmanagement::admin.agencies', compact('companies', 'agencies', 'appTickets', 'openDepartures', 'google', 'known', 'settings', 'lat', 'lng', 'owed',
            'web', 'wa', 'messages', 'webBookings'));
    }

    public function start(Request $request): RedirectResponse
    {
        try {
            $agency = $this->agencies->startFromGoogle($request->all(), auth()->id());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }
        return redirect()->route('admin.bus.show', $agency->id);
    }

    public function show(BusAgency $agency): View
    {
        $agency->loadCount(['vehicles', 'destinations', 'schedules']);
        $managers = BusStaff::with('user')->where('agency_id', $agency->id)->where('role', BusStaff::MANAGER)->get();
        $settings = BusSettings::all();
        $statements = BusStatement::where('agency_id', $agency->id)->orderByDesc('month')->limit(12)->get();
        $thisMonth = app(StatementService::class)->totals($agency, now()->startOfMonth());
        return view('busmanagement::admin.agency', compact('agency', 'managers', 'settings', 'statements', 'thisMonth'));
    }

    public function details(Request $request, BusAgency $agency): RedirectResponse
    {
        try {
            $this->agencies->saveDetails($agency, $request->all() + ['logo' => $request->file('logo')]);
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }
        Toastr::success(translate('Saved'));
        return back();
    }

    public function check(Request $request, BusAgency $agency): RedirectResponse
    {
        $data = $request->validate(['check' => 'required|string', 'done' => 'required|boolean']);
        try {
            $this->agencies->setCheck($agency, $data['check'], (bool)$data['done'], auth()->id());
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }
        return back();
    }

    /** The transport licence photo: kept private, seen by E-Ride staff only. */
    public function licence(Request $request, BusAgency $agency): RedirectResponse
    {
        $request->validate(['licence' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:8192']);
        $path = $request->file('licence')->store('bus/licences', 'local');
        if ($agency->licence_file) {
            Storage::disk('local')->delete($agency->licence_file);
        }
        $agency->update(['licence_file' => $path]);
        $this->agencies->setCheck($agency, 'licence', true, auth()->id());
        Toastr::success(translate('Licence kept. Only E-Ride staff can see it.'));
        return back();
    }

    public function licenceFile(BusAgency $agency): StreamedResponse
    {
        abort_unless($agency->licence_file && Storage::disk('local')->exists($agency->licence_file), 404);
        return Storage::disk('local')->response($agency->licence_file);
    }

    public function verify(Request $request, BusAgency $agency): RedirectResponse
    {
        try {
            [$agency, $login] = $this->agencies->verify($agency, $request->only(['name', 'email', 'password']), auth()->id());
        } catch (ValidationException $e) {
            return back()->withInput($request->except('password'))->withErrors($e->errors());
        }
        return back()->with('portal_login', ['login' => $login, 'url' => route('bus-partner.login')]);
    }

    public function pause(Request $request, BusAgency $agency): RedirectResponse
    {
        $data = $request->validate(['paused' => 'required|boolean', 'note' => 'nullable|string|max:300']);
        try {
            $this->agencies->setPaused($agency, (bool)$data['paused'], $data['note'] ?? null);
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }
        Toastr::success($data['paused'] ? translate('Online booking paused. Their counter keeps working.') : translate('Online booking back on.'));
        return back();
    }

    /** Testing only: E-Ride's own Fapshi sandbox for a test agency. */
    public function sandbox(BusAgency $agency): RedirectResponse
    {
        [$ok, $message] = $this->agencies->useEridesSandbox($agency);
        $ok ? Toastr::success($message) : Toastr::error($message);
        return back();
    }

    /** A statement paid outside the app (bank transfer, cash at the office). */
    public function statementPaid(Request $request, BusStatement $statement): RedirectResponse
    {
        $data = $request->validate(['reference' => 'required|string|max:100']);
        app(StatementService::class)->markPaid($statement, $data['reference'], auth()->id());
        Toastr::success(translate('Statement marked paid.'));
        return back();
    }

    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'answer_minutes' => 'required|integer|min:2|max:60',
            'pay_minutes' => 'required|integer|min:5|max:60',
            'open_days' => 'required|integer|min:1|max:60',
            'commission_app_pct' => 'required|numeric|min:0|max:50',
            'commission_counter_pct' => 'required|numeric|min:0|max:50',
            'statement_due_day' => 'required|integer|min:1|max:28',
            'late_pause_days' => 'required|integer|min:1|max:60',
            'refund_hours' => 'required|integer|min:6|max:168',
            'decline_pause_pct' => 'required|integer|min:0|max:100',
            'max_seats' => 'required|integer|min:1|max:10',
            'fee_payer' => 'required|in:customer,agency',
            'fee_percent' => 'required|numeric|min:0|max:20',
        ]);
        $data['enabled'] = $request->boolean('enabled') ? 1 : 0;
        foreach ($data as $key => $value) {
            updateBusinessSetting(keyName: 'bus_' . $key, settingType: BusSettings::TYPE, value: (string)$value);
        }
        Toastr::success(translate('Bus settings saved'));
        return back();
    }

    /** The bus website's switches, and the WhatsApp connection its messages use. */
    public function webSettings(Request $request): RedirectResponse
    {
        $request->validate([
            'wa_phone_number_id' => 'nullable|string|max:40',
            'wa_token' => 'nullable|string|max:1000',
            'wa_app_secret' => 'nullable|string|max:200',
            'wa_api_version' => 'nullable|string|max:10',
        ]);
        foreach (['booking', 'signup', 'signup_code', 'index', 'sms_backup'] as $key) {
            updateBusinessSetting(keyName: 'bus_web_' . $key, settingType: BusSettings::TYPE, value: $request->boolean('web_' . $key) ? '1' : '0');
        }
        \Modules\Gateways\Services\WhatsAppCloud::save([
            'enabled' => $request->boolean('wa_enabled'),
            'phone_number_id' => $request->input('wa_phone_number_id'),
            'token' => $request->input('wa_token'),
            'app_secret' => $request->input('wa_app_secret'),
            'api_version' => $request->input('wa_api_version'),
        ]);
        \App\Lib\BusinessSettingCache::flush();
        Toastr::success(translate('Website and messages settings saved'));
        return back();
    }
}
