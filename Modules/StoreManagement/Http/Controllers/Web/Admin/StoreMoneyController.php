<?php

namespace Modules\StoreManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreAdjustment;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StorePayment;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Entities\StoreStatement;
use Modules\StoreManagement\Lib\StoreMoney;
use Modules\StoreManagement\Lib\StoreSettings;
use Modules\StoreManagement\Service\StorePaymentService;
use Modules\StoreManagement\Service\StoreStatementService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Food & Shops money, for E-Ride to follow and check: of every order, how much is with the partner, how
 * much goes to the driver and how much is E-Ride's; what each partner owes now; and every payment into a
 * partner's own Fapshi, read again at Fapshi. The sums are StoreMoney's.
 */
class StoreMoneyController extends Controller
{
    public const TABS = ['partners', 'orders', 'payments'];

    private function filters(Request $request): array
    {
        $date = function (string $key, Carbon $default) use ($request) {
            try {
                return $request->filled($key) ? Carbon::createFromFormat('Y-m-d', (string)$request->query($key)) : $default;
            } catch (\Throwable) {
                return $default;
            }
        };
        $from = $date('from', now()->startOfMonth())->startOfDay();
        $to = $date('to', now())->endOfDay();
        return [
            'tab' => in_array($t = (string)$request->query('tab'), self::TABS, true) ? $t : 'partners',
            'from' => $from->lte($to) ? $from : $to->copy()->startOfDay(),
            'to' => $to,
            'store' => (string)$request->query('store', ''),
            'only' => $request->query('only') === 'problems' ? 'problems' : '',
        ];
    }

    /** Orders paid in the period (items at the hotel's bill are the hotel's own money: left out). */
    private function orders(array $f)
    {
        return StoreOrder::query()->whereBetween('paid_at', [$f['from'], $f['to']])->where('paid_to', '!=', StoreOrder::PAID_TO_ROOM_BILL)
            ->when($f['store'] !== '', fn($q) => $q->whereIn('store_id', Store::where('id', $f['store'])->orWhere('parent_id', $f['store'])->select('stores.id')));
    }

    private function sums($query)
    {
        return $query->selectRaw("COUNT(*) AS n, COALESCE(SUM(total + pay_fee), 0) AS paid,
            COALESCE(SUM(CASE WHEN paid_to = 'shop' THEN total + pay_fee ELSE 0 END), 0) AS with_stores,
            COALESCE(SUM(CASE WHEN paid_to = 'shop' THEN 0 ELSE total + pay_fee END), 0) AS with_eride,
            COALESCE(SUM(partner_earning), 0) AS store_part, COALESCE(SUM(driver_part), 0) AS driver_part, COALESCE(SUM(eride_part), 0) AS eride_part,
            COALESCE(SUM(refunded_amount), 0) AS refunded, COALESCE(SUM(CASE WHEN settled_at IS NULL AND refunded_amount < total THEN total ELSE 0 END), 0) AS going_on");
    }

    public function index(Request $request): View
    {
        $f = $this->filters($request);
        $data = [
            'f' => $f,
            'link' => ['tab' => $f['tab'], 'from' => $f['from']->toDateString(), 'to' => $f['to']->toDateString(), 'store' => $f['store'], 'only' => $f['only']],
            'stores' => Store::whereNull('parent_id')->orderBy('name')->get(['id', 'name']),
            'sum' => $this->sums($this->orders($f))->toBase()->first(),
            'problems' => StorePayment::whereIn('check_result', ['mismatch', 'missing'])->count(),
            'refundsWaiting' => (float)StoreRefund::where('status', StoreRefund::TO_SEND)->sum('amount'),
            'settings' => StoreSettings::all(),
        ];
        if ($f['tab'] === 'partners') {
            $brands = Store::whereNull('parent_id')->when($f['store'] !== '', fn($q) => $q->where('id', $f['store']))->orderBy('name')->paginate(25)->appends($data['link']);
            $data['partners'] = $brands->through(function (Store $brand) use ($f) {
                $s = $this->sums($this->orders(['store' => $brand->id] + $f))->toBase()->first();
                return (object)['store' => $brand, 'sum' => $s, 'owed' => StoreMoney::owed($brand), 'limit' => StoreMoney::limit($brand),
                    'held' => StoreMoney::heldFor($brand), 'balance' => $brand->balance(), 'percent' => StoreMoney::commissionPercent($brand)];
            });
        } elseif ($f['tab'] === 'orders') {
            $data['orders'] = $this->orders($f)->with(['store', 'trip:id,ref_id'])->latest('paid_at')->orderBy('id')->paginate(30)->appends($data['link']);
            $data['checks'] = StorePayment::whereIn('store_order_id', $data['orders']->pluck('id'))->where('status', StorePayment::SUCCESSFUL)->get()->groupBy('store_order_id');
        } else {
            $data['payments'] = StorePayment::with(['order', 'store'])
                ->when($f['only'] === 'problems', fn($q) => $q->whereIn('check_result', ['mismatch', 'missing']),
                    fn($q) => $q->whereNotNull('trans_id')->whereBetween('created_at', [$f['from'], $f['to']]))
                ->when($f['store'] !== '', fn($q) => $q->whereIn('store_id', Store::where('id', $f['store'])->orWhere('parent_id', $f['store'])->select('stores.id')))
                ->latest()->orderBy('id')->paginate(30)->appends($data['link']);
        }
        return view('storemanagement::admin.money.index', $data);
    }

    /** Every order of the period with who gets what, for a spreadsheet. */
    public function export(Request $request): StreamedResponse
    {
        $f = $this->filters($request);
        $name = 'food-money-' . $f['from']->toDateString() . '-' . $f['to']->toDateString() . '.csv';
        // Words that begin like a formula would run in a spreadsheet.
        $safe = fn($v) => is_string($v) && preg_match('/^[=+\-@\t\r]/', $v) ? "'" . $v : $v;
        return response()->streamDownload(function () use ($f, $safe) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Order', 'Paid on', 'Store', 'Status', 'Money is with', 'Items', 'Delivery', 'Mobile Money fee', 'Customer paid', 'Given back', 'Store part', 'Driver part',
                'E-Ride part', 'E-Ride % of items', 'Reseller', 'Store owes E-Ride', 'Statement', 'Money final on', 'Fapshi payments', 'Checked with Fapshi']);
            $this->orders($f)->with('store')->orderBy('paid_at')->orderBy('id')->chunk(300, function ($orders) use ($out, $safe) {
                $payments = StorePayment::whereIn('store_order_id', $orders->pluck('id'))->where('status', StorePayment::SUCCESSFUL)->get()->groupBy('store_order_id');
                $weeks = StoreStatement::whereIn('id', $orders->pluck('statement_id')->filter())->pluck('period_from', 'id');
                foreach ($orders as $o) {
                    $p = $payments->get($o->id, collect());
                    fputcsv($out, array_map($safe, [$o->ref_id, $o->paid_at?->format('Y-m-d H:i'), $o->store?->displayName(), $o->status, $o->paid_to === StoreOrder::PAID_TO_SHOP ? 'Store' : 'E-Ride',
                        $o->items_subtotal, $o->delivery_fee, $o->pay_fee, $o->total + $o->pay_fee, $o->refunded_amount, $o->partner_earning, $o->driver_part, $o->eride_part,
                        $o->commission, $o->reseller_commission, $o->owed_to_eride, $o->statement_id ? ($weeks[$o->statement_id] ?? null)?->format('Y-m-d') : '', $o->settled_at?->format('Y-m-d H:i'),
                        $p->pluck('trans_id')->implode(' '), $p->pluck('check_result')->filter()->implode(' ')]));
                }
            });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Reads one payment again at the partner's Fapshi. */
    public function check(StorePayment $payment): RedirectResponse
    {
        $service = app(StorePaymentService::class);
        // Still open here: settling it is the check.
        if (in_array($payment->status, StorePayment::OPEN, true)) {
            $service->sync($payment);
            $payment->refresh();
        }
        match ($service->check($payment)) {
            'ok' => Toastr::success(translate('Fapshi says the same as we have.')),
            'mismatch' => Toastr::error(translate('Fapshi says something else. Look at the payment.')),
            'missing' => Toastr::error(translate('Fapshi does not know this payment.')),
            default => Toastr::warning($payment->check_note === 'The keys of this store changed since this payment.' ? translate($payment->check_note) : translate('Fapshi did not answer. Try again in a minute.')),
        };
        return back();
    }

    // ------------------------------------------------------------ one partner

    /** What the general settings do not say for this business. Empty: as in the settings. */
    public function terms(Request $request, Store $store): RedirectResponse
    {
        $data = $request->validate(['commission_pct' => 'nullable|numeric|min:0|max:100', 'owed_limit' => 'nullable|numeric|min:0|max:100000000', 'own_payments_exempt' => 'nullable|boolean']);
        $brand = $store->brand();
        $brand->update(['commission_pct' => $data['commission_pct'] ?? null, 'owed_limit' => $data['owed_limit'] ?? null, 'own_payments_exempt' => $request->boolean('own_payments_exempt')]);
        app(StoreStatementService::class)->markLimit($brand);
        Toastr::success(translate('Saved. It counts from the next order.'));
        return back();
    }

    /** Money between E-Ride and this business outside its orders, with a reason. */
    public function adjust(Request $request, Store $store): RedirectResponse
    {
        $data = $request->validate(['amount' => 'required|numeric|min:1|max:100000000', 'side' => 'required|in:eride_owes,store_owes', 'note' => 'required|string|max:290']);
        $brand = $store->brand();
        StoreAdjustment::create([
            'store_id' => $brand->id, 'amount' => round((float)$data['amount'], 2) * ($data['side'] === 'eride_owes' ? 1 : -1), 'reason' => 'manual', 'note' => Str::limit(trim($data['note']), 290, ''),
            // No statements for a business whose customers pay E-Ride: it goes with its payouts.
            'settled_in' => $brand->connected() ? null : StoreAdjustment::IN_BALANCE, 'created_by' => $request->user()->id,
        ]);
        app(StoreStatementService::class)->markLimit($brand);
        Toastr::success($brand->connected() ? translate('Added. It goes on the next statement.') : translate('Added to what E-Ride holds for this business.'));
        return back();
    }

    /** What waits for a statement goes with the payouts instead (the business no longer has its own Fapshi). */
    public function toBalance(Store $store, string $adjustment): RedirectResponse
    {
        $brand = $store->brand();
        DB::transaction(function () use ($brand, $adjustment) {
            StoreAdjustment::where('store_id', $brand->id)->whereNull('settled_in')->lockForUpdate()->findOrFail($adjustment)->update(['settled_in' => StoreAdjustment::IN_BALANCE]);
        });
        app(StoreStatementService::class)->markLimit($brand);
        Toastr::success(translate('Added to what E-Ride holds for this business.'));
        return back();
    }
}
