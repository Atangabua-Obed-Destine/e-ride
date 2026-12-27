<?php

namespace App\StaffActivity;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusBooking;
use Modules\BusManagement\Entities\BusCompany;
use Modules\BusManagement\Entities\BusCompanyStaff;
use Modules\BusManagement\Entities\BusCompanyStatement;
use Modules\BusManagement\Entities\BusDeparture;
use Modules\BusManagement\Service\PaperService;

/**
 * The activity button of a bus company's head office: not the branches' daily work, but where a branch
 * needs a call. A seat request about to run out, app sales paused, a bus that should have left, a refund
 * late, and the company's own bill. A regional manager sees only their branches.
 */
class CompanyPanel
{
    private const EACH = 6;
    /** A request this close to its end: the branch is not looking. */
    private const LAST_MINUTES = 3;
    private const GONE_AFTER_MINUTES = 20;

    /** @param Collection<BusAgency> $branches the branches this person may see */
    public static function answer(object $who, BusCompany $company, BusCompanyStaff $staff, Collection $branches, ?string $seen, bool $fresh): array
    {
        $act = $staff->canAct();
        $gates = ['money' => in_array($staff->role, [BusCompanyStaff::DIRECTOR, BusCompanyStaff::ACCOUNTANT], true), 'director' => $staff->isDirector()];
        $sees = substr(sha1($branches->pluck('id')->sort()->implode(',')), 0, 12) . ($act ? '' : ':reads');
        return Board::answer(self::scope($company), $sees, $who, fn() => Board::gather([
            'requests' => fn() => self::requests($branches),
            'paused' => fn() => self::paused($branches, $act),
            'buses' => fn() => self::buses($branches),
            'refunds' => fn() => self::refunds($branches),
            'company' => fn() => self::company($company),
        ]), fn(array $l) => ($l['gate'] ?? null) === null || !empty($gates[$l['gate']]), fn() => self::tips($branches), $seen, $fresh, 6);
    }

    public static function scope(BusCompany $company): string
    {
        return 'company:' . $company->id;
    }

    private static function page(BusAgency $b): string
    {
        return route('bus-company.branches.show', $b->id);
    }

    private static function call(BusAgency $b): ?array
    {
        return Line::call(translate('Call the branch'), $b->phone);
    }

    private static function requests(Collection $branches): array
    {
        $rows = BusBooking::whereIn('agency_id', $branches->pluck('id'))->where('status', BusBooking::REQUESTED)->where('respond_by', '>', now())->orderBy('respond_by')->get(['id', 'agency_id', 'respond_by']);
        return $rows->groupBy('agency_id')->take(self::EACH)->map(function (Collection $mine, $id) use ($branches) {
            $b = $branches->firstWhere('id', $id);
            $by = $mine->first()->respond_by;
            $last = $by->lte(now()->addMinutes(self::LAST_MINUTES));
            return Line::make('branch_requests', $id, $last ? Line::NOW : Line::PROGRESS, [
                'title' => translate(key: $last ? '{branch}: nobody answers a seat request' : '{branch}: {n} seat request(s) to answer', replace: ['branch' => $b->branchLabel(), 'n' => $mine->count()]),
                'text' => $last ? translate('Two in a row without an answer pause the sales in the app.') : null, 'icon' => 'bi-ticket-perforated', 'by' => $by, 'by_text' => translate('to answer'),
                'ring' => $last ? Line::CHIME : 0, 'weight' => $last ? 12 : 5, 'url' => self::page($b), 'actions' => [self::call($b)],
            ]);
        })->values()->all();
    }

    private static function paused(Collection $branches, bool $act): array
    {
        $out = [];
        foreach ($branches as $b) {
            if ($b->online_paused_at) {
                $out[] = Line::make('branch_paused', $b->id, Line::NOW, ['title' => translate(key: '{branch}: sales in the app are paused', replace: ['branch' => $b->branchLabel()]),
                    'text' => $b->online_pause_auto ? translate('Two requests in a row got no answer.') : null, 'icon' => 'bi-pause-circle', 'since' => $b->online_paused_at,
                    'weight' => 8, 'ring' => $b->online_pause_auto ? Line::CHIME : 0, 'url' => self::page($b),
                    'actions' => [$act && $b->status === BusAgency::LIVE ? Line::button(translate('Resume app sales'), route('bus-company.branches.pause', $b->id), ['pause' => false]) : null, self::call($b)]]);
            }
            if ($b->status === BusAgency::PAUSED) {
                $out[] = Line::make('branch_stopped', $b->id, Line::NOW, ['title' => translate(key: '{branch}: E-Ride paused its online booking', replace: ['branch' => $b->branchLabel()]), 'text' => $b->pause_note, 'icon' => 'bi-slash-circle', 'weight' => 9, 'url' => self::page($b)]);
            }
        }
        return array_slice($out, 0, self::EACH * 2);
    }

    private static function buses(Collection $branches): array
    {
        $deps = BusDeparture::with('destination')->whereIn('agency_id', $branches->pluck('id'))->whereIn('status', BusDeparture::OPEN)->where('date', today()->toDateString())->orderBy('time')->get();
        $out = [];
        foreach ($deps->filter(fn($d) => $d->vehicle_id && $d->leavesAt()->lte(now()->subMinutes(self::GONE_AFTER_MINUTES)))->take(self::EACH) as $d) {
            $b = $branches->firstWhere('id', $d->agency_id);
            $out[] = Line::make('branch_gone', $d->id, Line::NOW, ['title' => translate(key: '{branch}: {bus} has not left', replace: ['branch' => $b->branchLabel(), 'bus' => PaperService::label($d)]), 'text' => translate('Or nobody marked it as gone.'),
                'icon' => 'bi-bus-front', 'by' => $d->leavesAt(), 'by_text' => translate('to leave'), 'weight' => 6, 'url' => self::page($b), 'actions' => [self::call($b)]]);
        }
        foreach ($deps->filter(fn($d) => !$d->vehicle_id && $d->leavesAt()->isFuture())->groupBy('agency_id')->take(self::EACH) as $id => $mine) {
            $b = $branches->firstWhere('id', $id);
            $out[] = Line::make('branch_no_bus', $id, Line::NOW, ['title' => translate(key: '{branch}: {n} departure(s) today without a bus', replace: ['branch' => $b->branchLabel(), 'n' => $mine->count()]),
                'text' => $mine->take(3)->map(fn($d) => PaperService::label($d))->implode(', '), 'icon' => 'bi-exclamation-triangle', 'by' => $mine->first()->leavesAt(), 'by_text' => translate('to leave'),
                'weight' => 7, 'url' => self::page($b), 'actions' => [self::call($b)]]);
        }
        return $out;
    }

    private static function refunds(Collection $branches): array
    {
        return BusBooking::whereIn('agency_id', $branches->pluck('id'))->where('refund_status', 'due')
            ->selectRaw('agency_id, count(*) as n, min(refund_due_by) as first_due, sum(coalesce(nullif(refund_owed, 0), refund_amount)) as owed')->groupBy('agency_id')->get()
            ->map(function ($r) use ($branches) {
                $b = $branches->firstWhere('id', $r->agency_id);
                $by = $r->first_due ? Carbon::parse($r->first_due) : null;
                $late = $by && $by->isPast();
                return Line::make('branch_refunds', $b->id, $late ? Line::NOW : Line::PROGRESS, [
                    'title' => translate(key: $late ? '{branch}: {n} refund(s) to send, one is late' : '{branch}: {n} refund(s) to send', replace: ['branch' => $b->branchLabel(), 'n' => $r->n]),
                    'icon' => 'bi-arrow-counterclockwise', 'by' => $by, 'by_text' => translate('to send'), 'money' => $r->owed, 'weight' => $late ? 8 : 4, 'ring' => $late ? Line::CHIME : 0, 'url' => self::page($b), 'actions' => [self::call($b)]]);
            })->all();
    }

    /** The company's own bill and its Fapshi account. */
    private static function company(BusCompany $company): array
    {
        $out = [];
        if ($company->collectsMoney() && !$company->fapshi_ok_at) {
            $out[] = Line::make('company_fapshi', $company->id, Line::NOW, ['title' => translate('Passengers cannot pay you yet'), 'text' => translate('Connect the company Fapshi account and test it.'),
                'icon' => 'bi-phone-vibrate', 'weight' => 9, 'gate' => 'director', 'url' => route('bus-company.money')]);
        }
        foreach (BusCompanyStatement::where('company_id', $company->id)->where('status', 'due')->where('total', '>', 0)->orderBy('due_on')->limit(3)->get() as $s) {
            $late = $s->due_on->lt(today());
            $out[] = Line::make('company_statement', $s->id, $late ? Line::NOW : Line::LATER, [
                'title' => translate(key: $late ? 'Your E-Ride statement of {month} is late' : 'An E-Ride statement to pay: {month}', replace: ['month' => $s->month->translatedFormat('F')]),
                'icon' => 'bi-receipt', 'by' => $s->due_on->copy()->endOfDay(), 'by_text' => translate('to pay'), 'money' => $s->total, 'weight' => $late ? 9 : 3, 'gate' => 'money', 'url' => route('bus-company.money')]);
        }
        return $out;
    }

    // ------------------------------------------------------------ what E-Ride noticed

    private static function tips(Collection $branches): array
    {
        $out = [];
        // One branch much slower to answer than the others.
        $known = $branches->filter(fn($b) => $b->answer_seconds_avg > 0 && $b->status === BusAgency::LIVE)->sortByDesc('answer_seconds_avg')->values();
        if ($known->count() >= 2) {
            $slow = $known->first();
            $rest = $known->slice(1)->avg('answer_seconds_avg');
            if ($slow->answer_seconds_avg >= 240 && $slow->answer_seconds_avg >= 2 * $rest) {
                $out[] = ['id' => 'slow_branch:' . $slow->id . ':' . now()->format('oW'), 'icon' => 'bi-stopwatch', 'url' => self::page($slow), 'actions' => [],
                    'text' => translate(key: '{branch} answers a seat request in about {n} minutes, your other branches in {m}.', replace: ['branch' => $slow->branchLabel(), 'n' => (int)round($slow->answer_seconds_avg / 60), 'm' => max(1, (int)round($rest / 60))])];
            }
        }
        $lost = BusBooking::whereIn('agency_id', $branches->pluck('id'))->where('source', BusBooking::APP)->where('status', BusBooking::EXPIRED)->whereNull('accepted_at')->where('created_at', '>=', now()->subDays(7))
            ->selectRaw('agency_id, count(*) as n, sum(amount) as worth')->groupBy('agency_id')->orderByDesc('n')->first();
        if ($lost && $lost->n >= 3 && ($b = $branches->firstWhere('id', $lost->agency_id))) {
            $out[] = ['id' => 'lost:' . $b->id . ':' . now()->format('oW') . ':' . intdiv($lost->n, 3), 'icon' => 'bi-telephone-x', 'url' => self::page($b), 'actions' => [],
                'text' => translate(key: '{branch} left {n} seat requests without an answer this week, worth {sum}.', replace: ['branch' => $b->branchLabel(), 'n' => $lost->n, 'sum' => getCurrencyFormat((float)$lost->worth)])];
        }
        return $out;
    }
}
