<?php

namespace Modules\UserManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Modules\UserManagement\Entities\AccountClosure;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Service\AccountClosing;

/** E-Ride admin: accounts that were closed, by the person or by staff, and what closing one does. */
class ClosedAccountController extends Controller
{
    public const TABS = ['waiting', 'hidden', 'erased'];

    public function __construct(protected AccountClosing $closing)
    {
    }

    public function index(Request $request): View
    {
        $tab = in_array($request->query('tab'), self::TABS, true) ? $request->query('tab') : 'waiting';
        $type = in_array($request->query('type'), [CUSTOMER, DRIVER], true) ? $request->query('type') : null;
        $search = trim((string)$request->query('search'));
        $people = fn(string $tab) => User::onlyTrashed()->whereIn('user_type', $type ? [$type] : [CUSTOMER, DRIVER])
            ->when($tab === 'hidden',
                fn($q) => $q->whereNotIn('id', AccountClosure::whereIn('status', [AccountClosure::WAITING, AccountClosure::ERASED])->select('user_id')),
                fn($q) => $q->whereIn('id', AccountClosure::where('status', $tab)->select('user_id')));
        $rows = $people($tab)->when($search !== '', fn($q) => $q->where(fn($q) => $q->where('phone', 'like', "%$search%")->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%$search%"])))
            ->orderByDesc('deleted_at')->paginate(20)->withQueryString();
        return view('usermanagement::admin.closed-account.index', [
            'tab' => $tab, 'type' => $type, 'search' => $search, 'rows' => $rows,
            'counts' => collect(self::TABS)->mapWithKeys(fn($t) => [$t => $people($t)->count()]),
            'closures' => $this->closing->latestOf($rows->pluck('id')->all()),
            'settings' => AccountClosing::settings(),
        ]);
    }

    public function settings(): View
    {
        return view('usermanagement::admin.closed-account.settings', ['settings' => AccountClosing::settings(), 'waiting' => AccountClosure::where('status', AccountClosure::WAITING)->count()]);
    }

    public function saveSettings(Request $request): RedirectResponse
    {
        $data = $request->validate(['mode' => 'required|in:' . AccountClosing::ERASE . ',' . AccountClosing::HIDE, 'days' => 'required|integer|min:0|max:' . AccountClosing::MAX_DAYS]);
        AccountClosing::saveSettings($data['mode'], (int)$data['days']);
        Toastr::success(translate('Saved'));
        return back();
    }

    public function keep(string $id): RedirectResponse
    {
        $user = User::onlyTrashed()->whereIn('user_type', [CUSTOMER, DRIVER])->findOrFail($id);
        $this->closing->keep($user)
            ? Toastr::success(translate('The account is open again. The person signs in as before.'))
            : Toastr::error(translate('This account was erased: there is nothing left to open.'));
        return back();
    }

    public function erase(Request $request, string $id): RedirectResponse
    {
        $user = User::onlyTrashed()->whereIn('user_type', [CUSTOMER, DRIVER])->findOrFail($id);
        if ($request->input('sure') !== '1') {
            Toastr::error(translate('Tick the box first: erasing cannot be undone.'));
            return back();
        }
        if ($stops = $this->closing->stops($user)) {
            Toastr::error(implode(' ', $stops));
            return back();
        }
        $this->closing->eraseNow($user, auth()->id());
        Toastr::success(translate('Erased. Nothing says who this person was any more.'));
        return back();
    }
}
