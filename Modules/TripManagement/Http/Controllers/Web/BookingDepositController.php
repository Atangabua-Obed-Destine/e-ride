<?php

namespace Modules\TripManagement\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\TripManagement\Entities\DepositCase;
use Modules\TripManagement\Entities\MoneyBack;
use Modules\TripManagement\Entities\TripDeposit;
use Modules\TripManagement\Lib\DepositSettings;
use Modules\TripManagement\Service\DepositCases;
use Modules\TripManagement\Service\TripDepositService;

/** Trip management > Booking deposits: every deposit, and the settings. */
class BookingDepositController extends Controller
{
    public const STATUSES = [
        TripDeposit::AWAITING, TripDeposit::PAID, TripDeposit::HELD, TripDeposit::APPLIED,
        TripDeposit::FORFEITED, TripDeposit::REFUNDED, TripDeposit::EXPIRED,
    ];

    public function index(Request $request): View
    {
        $this->authorize('trip_view');
        $status = in_array($request->query('status'), self::STATUSES) ? $request->query('status') : null;
        $search = trim((string)$request->query('search', ''));
        $deposits = TripDeposit::with(['trip:id,ref_id,type,current_status', 'customer:id,first_name,last_name,phone', 'driver:id,first_name,last_name,phone'])
            ->when($status, fn($q) => $q->where('status', $status))
            ->when($search !== '', fn($q) => $q->whereHas('trip', fn($t) => $t->where('ref_id', 'like', '%' . $search . '%')))
            ->latest()
            ->paginate(paginationLimit())
            ->withQueryString();

        $since = now()->startOfMonth();
        $stats = [
            'held' => (float)TripDeposit::whereIn('status', [TripDeposit::PAID, TripDeposit::HELD])->sum('amount'),
            'forfeited' => (float)TripDeposit::where('status', TripDeposit::FORFEITED)->where('settled_at', '>=', $since)->sum('amount'),
            'to_drivers' => (float)TripDeposit::where('status', TripDeposit::FORFEITED)->where('settled_at', '>=', $since)->sum('driver_share'),
            'refunded' => (float)TripDeposit::where('status', TripDeposit::REFUNDED)->where('settled_at', '>=', $since)->sum('refunded_amount'),
            'expired' => TripDeposit::where('status', TripDeposit::EXPIRED)->where('settled_at', '>=', $since)->count(),
        ];
        return view('tripmanagement::admin.booking-deposit.index', compact('deposits', 'status', 'search', 'stats'));
    }

    /** Deposits of rides that did not take place: what happened, what the customer says, and E-Ride's decision. */
    public function cases(Request $request, DepositCases $service): View
    {
        $this->authorize('trip_view');
        $tab = in_array($request->query('tab'), ['quiet', 'decided'], true) ? $request->query('tab') : 'asked';
        $cases = DepositCase::with(['deposit', 'trip:id,ref_id,type,is_move,ride_request_type,scheduled_at', 'customer:id,first_name,last_name,phone', 'driver:id,first_name,last_name,phone', 'decider:id,first_name'])
            ->when($tab === 'asked', fn($q) => $q->where('status', DepositCase::OPEN)->whereNotNull('asked_at')->oldest('asked_at'))
            ->when($tab === 'quiet', fn($q) => $q->where('status', DepositCase::OPEN)->whereNull('asked_at')->oldest())
            ->when($tab === 'decided', fn($q) => $q->where('status', DepositCase::DECIDED)->latest('decided_at'))
            ->paginate(20)->withQueryString();
        $counts = [
            'asked' => DepositCase::where('status', DepositCase::OPEN)->whereNotNull('asked_at')->count(),
            'quiet' => DepositCase::where('status', DepositCase::OPEN)->whereNull('asked_at')->count(),
            'held' => (float)DepositCase::where('status', DepositCase::OPEN)->sum('amount'),
        ];
        return view('tripmanagement::admin.booking-deposit.cases', compact('cases', 'tab', 'counts', 'service'));
    }

    public function decide(Request $request, DepositCase $case, DepositCases $service): RedirectResponse
    {
        $this->authorize('trip_edit');
        $data = $request->validate(['to_customer' => 'required|numeric|min:0', 'to_driver' => 'nullable|numeric|min:0', 'note' => 'nullable|string|max:500']);
        try {
            $case = $service->decide($case, $request->user(), (float)$data['to_customer'], (float)($data['to_driver'] ?? 0), $data['note'] ?? null);
        } catch (ValidationException $e) {
            Toastr::error(collect($e->errors())->flatten()->first());
            return back()->withInput();
        }
        Toastr::success($case->to_customer > 0 ? translate('Decided, and the customer was told. Now send the money: it is in To send back.') : translate('Decided.'));
        return back();
    }

    /** Money to send back by Mobile Money: what E-Ride agreed to give back. */
    public function moneyBack(Request $request): View
    {
        $this->authorize('trip_view');
        $status = $request->query('status') === MoneyBack::SENT ? MoneyBack::SENT : MoneyBack::PENDING;
        $rows = MoneyBack::with(['trip:id,ref_id,type', 'customer:id,first_name,last_name,phone', 'sentBy:id,first_name'])->where('status', $status)
            ->when($status === MoneyBack::PENDING, fn($q) => $q->oldest(), fn($q) => $q->latest('sent_at'))
            ->paginate(paginationLimit())->withQueryString();
        $waiting = ['count' => MoneyBack::where('status', MoneyBack::PENDING)->count(), 'sum' => (float)MoneyBack::where('status', MoneyBack::PENDING)->sum('amount')];
        return view('tripmanagement::admin.booking-deposit.money-back', compact('rows', 'status', 'waiting'));
    }

    public function moneyBackSent(Request $request, string $id, TripDepositService $deposits): RedirectResponse
    {
        $this->authorize('trip_edit');
        $data = $request->validate(['reference' => 'required|string|max:60']);
        $deposits->markSent(MoneyBack::findOrFail($id), $request->user(), trim($data['reference']))
            ? Toastr::success(translate('Marked as sent. The customer was told, with the reference.'))
            : Toastr::warning(translate('This one was already marked as sent.'));
        return back();
    }

    public function settings(): View
    {
        $this->authorize('trip_view');
        $settings = DepositSettings::all();
        return view('tripmanagement::admin.booking-deposit.settings', compact('settings'));
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $this->authorize('trip_edit');
        $data = $request->validate([
            'status' => 'nullable|boolean',
            'window_minutes' => 'required|integer|min:1|max:30',
            'scheduled_timing' => 'required|in:accept,booking,before_pickup',
            'scheduled_reminder_minutes' => 'required|integer|min:0|max:1440',
            'scheduled_before_minutes' => 'required|integer|min:10|max:1440',
            'scheduled_window_minutes' => 'required|integer|min:1|max:1440',
            'scheduled_free_cancel_minutes' => 'required|integer|min:0|max:2880',
            'scheduled_no_driver_minutes' => 'required|integer|min:0|max:240',
            'free_cancel_seconds' => 'required|integer|min:0|max:600',
            'late_minutes' => 'required|integer|min:1|max:120',
            'admin_share_percent' => 'required|numeric|min:0|max:100',
            'ask_days' => 'required|integer|min:1|max:90',
        ]);
        $save = fn(string $key, $value) => updateBusinessSetting(keyName: $key, settingType: TRIP_SETTINGS, value: (string)$value);
        $save('booking_deposit_status', $request->boolean('status') ? '1' : '0');
        $save('booking_deposit_window_minutes', $data['window_minutes']);
        $save('booking_deposit_scheduled_timing', $data['scheduled_timing']);
        $save('booking_deposit_scheduled_reminder_minutes', $data['scheduled_reminder_minutes']);
        $save('booking_deposit_scheduled_before_minutes', $data['scheduled_before_minutes']);
        $save('booking_deposit_scheduled_window_minutes', $data['scheduled_window_minutes']);
        $save('booking_deposit_scheduled_free_cancel_minutes', $data['scheduled_free_cancel_minutes']);
        $save('booking_deposit_scheduled_no_driver_minutes', $data['scheduled_no_driver_minutes']);
        $save('booking_deposit_free_cancel_seconds', $data['free_cancel_seconds']);
        $save('booking_deposit_late_minutes', $data['late_minutes']);
        $save('booking_deposit_admin_share_percent', $data['admin_share_percent']);
        $save('booking_deposit_ask_days', $data['ask_days']);
        Cache::forget(CACHE_BUSINESS_SETTINGS);
        Toastr::success(translate('Booking deposit settings saved'));
        return back();
    }
}
