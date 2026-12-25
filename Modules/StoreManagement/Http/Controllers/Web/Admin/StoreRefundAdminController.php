<?php

namespace Modules\StoreManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Service\StoreRefundService;

/** Money back to Food & Shops customers, as E-Ride's staff work it. The rules are in StoreRefundService. */
class StoreRefundAdminController extends Controller
{
    public const TABS = ['decide', 'send', 'store', 'sent', 'all'];

    public function __construct(protected StoreRefundService $refunds)
    {
    }

    public static function tab(string $tab)
    {
        return match ($tab) {
            'decide' => StoreRefund::whereIn('status', [StoreRefund::TO_DECIDE, StoreRefund::DISPUTED]),
            'send' => StoreRefund::where('status', StoreRefund::TO_SEND)->where('sender', StoreRefund::BY_ERIDE),
            'store' => StoreRefund::where(fn($q) => $q->where('status', StoreRefund::ASKED)
                ->orWhere(fn($w) => $w->where('status', StoreRefund::TO_SEND)->where('sender', StoreRefund::BY_STORE))),
            'sent' => StoreRefund::where('status', StoreRefund::SENT),
            default => StoreRefund::query(),
        };
    }

    public function index(Request $request): View
    {
        $filters = [
            'tab' => in_array($t = (string)$request->query('tab'), self::TABS, true) ? $t : 'decide',
            'store' => (string)$request->query('store', ''),
            'search' => trim((string)$request->query('search', '')),
        ];
        $like = '%' . addcslashes($filters['search'], '%_\\') . '%';
        $rows = self::tab($filters['tab'])
            ->with(['order.items', 'order.store', 'order.trip.driver', 'order.customer', 'store.parent', 'customer', 'driver', 'decider', 'events.user'])
            ->when($filters['store'] !== '', fn($q) => $q->where('brand_id', $filters['store']))
            ->when($filters['search'] !== '', fn($q) => $q->where(fn($w) => $w->where('phone', 'like', $like)->orWhere('phone_name', 'like', $like)
                ->orWhere('sent_ref', 'like', $like)->orWhereIn('store_order_id', StoreOrder::query()->where('ref_id', ltrim($filters['search'], '#'))->select('store_orders.id'))));
        match ($filters['tab']) {
            'decide', 'store' => $rows->oldest(),
            'send' => $rows->orderBy('send_by'),
            default => $rows->latest('updated_at'),
        };
        return view('storemanagement::admin.refunds.index', [
            'rows' => $rows->orderBy('id')->paginate(12)->appends($filters),
            'filters' => $filters,
            'counts' => collect(self::TABS)->mapWithKeys(fn($t) => [$t => $t === 'all' ? null : self::tab($t)->count()])->all(),
            'stores' => Store::whereNull('parent_id')->orderBy('name')->get(['id', 'name']),
            'refunds' => $this->refunds,
        ]);
    }

    public function decide(Request $request, StoreRefund $refund): RedirectResponse
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:0|max:100000000',
            'bearer' => ['nullable', Rule::in(array_keys(StoreRefund::BEARERS))],
            'credit' => 'nullable|numeric|min:0|max:100000000',
            'charge' => 'nullable|numeric|min:0|max:100000000',
            'note' => 'nullable|string|max:590',
        ]);
        $number = fn($key) => isset($data[$key]) ? (float)$data[$key] : null;
        return $this->run(fn() => $this->refunds->decide($refund, $request->user(), (float)$data['amount'], (string)($data['bearer'] ?? ''),
            $data['note'] ?? null, $number('credit'), $number('charge')), translate('Decided. The customer was told.'));
    }

    /** E-Ride sent its own refund by Mobile Money. */
    public function sent(Request $request, StoreRefund $refund): RedirectResponse
    {
        $data = $request->validate(['reference' => 'required|string|max:78']);
        return $this->run(fn() => $this->refunds->markSent($refund, $request->user(), StoreRefund::BY_ERIDE, $data['reference']), translate('Marked as sent. The customer was told.'));
    }

    public function takeOver(Request $request, StoreRefund $refund): RedirectResponse
    {
        return $this->run(fn() => $this->refunds->takeOver($refund, $request->user()), translate('E-Ride sends this money now. The store owes it on its next statement.'));
    }

    public function dispute(Request $request, StoreRefund $refund): RedirectResponse
    {
        $data = $request->validate(['was_sent' => 'required|boolean', 'note' => 'nullable|string|max:590']);
        return $this->run(fn() => $this->refunds->settleDispute($refund, $request->user(), (bool)$data['was_sent'], $data['note'] ?? null), translate('Saved. The customer was told.'));
    }

    /** Staff open one themselves, from the order's page: a complaint by phone or in writing. */
    public function open(Request $request, StoreOrder $order): RedirectResponse
    {
        $data = $request->validate(['amount' => 'required|numeric|min:1|max:100000000', 'words' => 'required|string|max:590']);
        return $this->run(fn() => $this->refunds->openByStaff($order, $request->user(), (float)$data['amount'], $data['words']), translate('Refund opened. Decide it now.'));
    }

    private function run(callable $do, string $done): RedirectResponse
    {
        try {
            $do();
            Toastr::success($done);
        } catch (ValidationException $e) {
            Toastr::error(collect($e->errors())->flatten()->first());
        }
        return back();
    }
}
