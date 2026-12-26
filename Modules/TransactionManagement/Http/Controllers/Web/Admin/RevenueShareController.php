<?php

namespace Modules\TransactionManagement\Http\Controllers\Web\Admin;

use Brian2694\Toastr\Facades\Toastr;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Validation\ValidationException;
use Modules\TransactionManagement\Entities\RevenueShareLine;
use Modules\TransactionManagement\Entities\RevenueShareStatement;
use Modules\TransactionManagement\Lib\RevenueShareSettings;
use Modules\TransactionManagement\Service\RevenueShareService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Money > Revenue share: the technology partner's monthly statements. */
class RevenueShareController extends Controller
{
    use AuthorizesRequests;

    public function __construct(protected RevenueShareService $service)
    {
    }

    public function index()
    {
        $this->authorize('transaction_view');
        $settings = RevenueShareSettings::all();
        $month = now()->startOfMonth();
        $preview = $this->service->preview($month);
        return view('transactionmanagement::admin.revenue-share.index', [
            'settings' => $settings,
            'pilotEnds' => RevenueShareSettings::pilotEnds($settings),
            'month' => $month,
            'preview' => RevenueShareService::byService($preview),
            'previewCount' => $preview->count(),
            'statements' => RevenueShareStatement::orderByDesc('month')->paginate(24),
        ]);
    }

    public function settings(Request $request): RedirectResponse
    {
        $this->authorize('transaction_export');
        $data = $request->validate([
            'status' => 'nullable|in:0,1',
            'partner_name' => 'required|string|max:60',
            'launch_date' => 'nullable|date',
            'pilot_months' => 'required|integer|min:0|max:36',
            'transport_pilot_percent' => 'required|numeric|min:0|max:100',
            'transport_percent' => 'required|numeric|min:0|max:100',
            'services_percent' => 'required|numeric|min:0|max:100',
            'bus_percent' => 'required|numeric|min:0|max:100',
            'food_counts' => 'nullable|in:0,1',
            'food_percent' => 'required|numeric|min:0|max:100',
            'statement_day' => 'required|integer|min:1|max:28',
            'flag_day' => 'required|integer|min:1|max:28|gte:statement_day',
            'pay_day' => 'required|integer|min:1|max:28|gte:flag_day',
        ]);
        $data['status'] = $request->boolean('status') ? '1' : '0';
        $data['food_counts'] = $request->boolean('food_counts') ? '1' : '0';
        RevenueShareSettings::save($data);
        Toastr::success(translate('Saved'));
        return back();
    }

    /** Builds a month's draft (a past month, or this month so far). */
    public function generate(Request $request): RedirectResponse
    {
        $this->authorize('transaction_export');
        $data = $request->validate(['month' => 'required|date_format:Y-m']);
        $month = Carbon::createFromFormat('Y-m-d', $data['month'] . '-01')->startOfMonth();
        if ($month->gt(now()->startOfMonth())) {
            return back()->withErrors(['month' => translate('Choose this month or an earlier one.')]);
        }
        $statement = $this->service->generate($month);
        if ($statement->status !== RevenueShareStatement::DRAFT) {
            Toastr::info(translate('This month is already issued. It does not change any more.'));
        }
        return redirect()->route('admin.revenue-share.show', $statement->id);
    }

    public function show(Request $request, RevenueShareStatement $statement)
    {
        $this->authorize('transaction_view');
        $all = $statement->lines()->get();
        $lines = $statement->lines()
            ->when($request->filled('service'), fn($q) => $q->where('service', $request->input('service')))
            ->when($request->input('show') === 'flagged', fn($q) => $q->whereNotNull('flag'))
            ->orderBy('earned_at')
            ->paginate(100)->withQueryString();
        return view('transactionmanagement::admin.revenue-share.show', [
            'statement' => $statement,
            'lines' => $lines,
            'byService' => RevenueShareService::byService($all),
            'openFlags' => $all->where('flag', RevenueShareLine::FLAG_OPEN)->count(),
            'settings' => RevenueShareSettings::all(),
            'canIssue' => $statement->status === RevenueShareStatement::DRAFT && $statement->month->lt(now()->startOfMonth()),
        ]);
    }

    public function issue(RevenueShareStatement $statement): RedirectResponse
    {
        $this->authorize('transaction_export');
        if ($statement->month->gte(now()->startOfMonth())) {
            return back()->withErrors(['statement' => translate('A month can only be issued once it is over.')]);
        }
        $this->service->issue($statement);
        Toastr::success(translate('Statement issued'));
        return back();
    }

    public function flag(Request $request, RevenueShareLine $line): RedirectResponse
    {
        $this->authorize('transaction_view');
        $data = $request->validate(['note' => 'required|string|max:500']);
        return $this->attempt(fn() => $this->service->flag($line, $data['note'], auth()->id()), translate('Line flagged. It is held back until answered.'));
    }

    public function answer(Request $request, RevenueShareLine $line): RedirectResponse
    {
        $this->authorize('transaction_export');
        $data = $request->validate(['decision' => 'required|in:upheld,dismissed', 'answer' => 'nullable|string|max:500']);
        return $this->attempt(fn() => $this->service->answer($line, $data['decision'] === 'upheld', $data['answer'] ?? null, auth()->id()), translate('Answer saved'));
    }

    public function adjustment(Request $request, RevenueShareStatement $statement): RedirectResponse
    {
        $this->authorize('transaction_export');
        $data = $request->validate([
            'service' => 'required|in:transport,services,food,bus',
            'amount' => 'required|numeric|not_in:0|between:-100000000,100000000',
            'note' => 'required|string|max:300',
        ]);
        return $this->attempt(fn() => $this->service->addAdjustment($statement, $data['service'], (float)$data['amount'], $data['note'], auth()->id()), translate('Adjustment added'));
    }

    public function removeAdjustment(RevenueShareLine $line): RedirectResponse
    {
        $this->authorize('transaction_export');
        return $this->attempt(fn() => $this->service->removeAdjustment($line), translate('Adjustment removed'));
    }

    public function paid(Request $request, RevenueShareStatement $statement): RedirectResponse
    {
        $this->authorize('transaction_export');
        $data = $request->validate([
            'amount' => 'required|numeric|min:0',
            'reference' => 'required|string|max:120',
            'paid_on' => 'nullable|date|before_or_equal:today',
        ]);
        return $this->attempt(fn() => $this->service->markPaid($statement, (float)$data['amount'], $data['reference'], $data['paid_on'] ?? null, auth()->id()), translate('Marked paid'));
    }

    public function csv(RevenueShareStatement $statement): StreamedResponse
    {
        $this->authorize('transaction_export');
        $name = 'revenue-share-' . $statement->month->format('Y-m') . '.csv';
        return response()->streamDownload(function () use ($statement) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Date', 'Service', 'Kind', 'Reference', 'Payment reference', 'Method', 'E-Ride earning (no VAT)', 'Share %', 'Partner', 'E-Ride', 'Flag', 'Flag note', 'Answer']);
            $statement->lines()->orderBy('earned_at')->chunk(500, function ($lines) use ($out) {
                foreach ($lines as $l) {
                    fputcsv($out, [
                        $l->earned_at?->format('Y-m-d H:i'), $l->service, $l->kind, $l->reference, $l->payment_ref, $l->method,
                        $l->base, $l->share_percent, $l->partner_amount, $l->eride_amount, $l->flag, $l->flag_note, $l->answer,
                    ]);
                }
            });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv']);
    }

    protected function attempt(callable $fn, string $ok): RedirectResponse
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }
        Toastr::success($ok);
        return back();
    }
}
