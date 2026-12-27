<?php

namespace App\StaffActivity;

use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusBooking;
use Modules\BusManagement\Entities\BusClosure;
use Modules\BusManagement\Entities\BusDeparture;
use Modules\BusManagement\Entities\BusStaff;
use Modules\BusManagement\Entities\BusStatement;
use Modules\BusManagement\Entities\BusTicket;
use Modules\BusManagement\Entities\BusWaitlist;
use Modules\BusManagement\Http\Controllers\Web\Partner\PaperController;
use Modules\BusManagement\Lib\BusSettings;
use Modules\BusManagement\Service\BookingService;
use Modules\BusManagement\Service\ClosureService;
use Modules\BusManagement\Service\PaperService;
use Modules\BusManagement\Service\ScheduleService;

/**
 * The activity button of a bus agency (one branch): seat requests with their countdown, who still pays,
 * the paper sheets, buses to board or that should have left, departures without a bus, refunds to send and
 * E-Ride's statement. The counter answers a request here when nothing has to be looked at first; an ID or
 * a paper sheet to check, money and refusals open their page.
 */
class BusPanel
{
    private const EACH = 8;
    /** Boarding is worth a line this long before the bus leaves. */
    private const BOARD_BEFORE_MINUTES = 60;
    /** A bus not marked as gone this long after its time. */
    private const GONE_AFTER_MINUTES = 10;

    /** Who sees a line: the counter (and the manager), who boards, or the manager alone. */
    private const GATES = [
        'desk' => [BusStaff::MANAGER, BusStaff::COUNTER],
        'board' => [BusStaff::MANAGER, BusStaff::COUNTER, BusStaff::BOARDING],
        'manager' => [BusStaff::MANAGER],
    ];

    public static function answer(object $who, BusAgency $agency, BusStaff $staff, ?string $seen, bool $fresh): array
    {
        $extra = ['marks' => null];
        if (in_array($staff->role, self::GATES['desk'], true)) {
            // What the pages show by themselves: the badge of Today, and the paper sheet alarm with its pause bar.
            $extra = self::shown($agency, $fresh);
        }
        return Board::answer(self::scope($agency), 'all', $who, fn() => Board::gather([
            'requests' => fn() => self::requests($agency),
            'paying' => fn() => self::paying($agency),
            'paper' => fn() => self::paper($agency),
            'buses' => fn() => self::buses($agency),
            'refunds' => fn() => self::refunds($agency),
            'closures' => fn() => self::closures($agency),
            'agency' => fn() => self::agency($agency),
        ]), fn(array $l) => in_array($staff->role, self::GATES[$l['gate'] ?? 'manager'], true), fn() => self::tips($agency), $seen, $fresh, 5, $extra);
    }

    /** @return array{marks: array{requests: int}, paper: array} */
    private static function shown(BusAgency $agency, bool $fresh = false): array
    {
        $key = 'staff_activity:bus-shown:' . $agency->id . ':' . app()->getLocale();
        $fresh && cache()->forget($key);
        return cache()->remember($key, 5, fn() => ['marks' => ['requests' => self::waiting($agency)->count()], 'paper' => PaperController::state(app(PaperService::class), $agency)]);
    }

    public static function scope(BusAgency $agency): string
    {
        return 'bus:' . $agency->id;
    }

    private static function waiting(BusAgency $agency)
    {
        return BusBooking::where('agency_id', $agency->id)->where('status', BusBooking::REQUESTED)->where('respond_by', '>', now());
    }

    private static function requests(BusAgency $agency): array
    {
        $rows = self::waiting($agency)->with(['tickets', 'departure.destination', 'customer'])->orderBy('respond_by')->limit(self::EACH + 1)->get();
        $paper = PaperService::on($agency);
        $today = route('bus-partner.today');
        $out = $rows->take(self::EACH)->map(function (BusBooking $b) use ($agency, $paper, $today) {
            $look = BookingService::needsIdCheck($b, $agency->rules) ? translate('Look at the ID first') : ($paper ? translate('Pencil the seats first') : null);
            return Line::make('seats', $b->id, Line::NOW, [
                'title' => translate(key: '{name} asks for {n} seat(s)', replace: ['name' => self::booker($b), 'n' => $b->tickets->count()]),
                'text' => implode(' · ', array_filter([self::label($b->departure), self::seats($b), $look])), 'money' => $b->amount,
                'icon' => 'bi-ticket-perforated', 'since' => $b->created_at, 'by' => $b->respond_by, 'by_text' => translate('to answer'), 'ring' => Line::RING, 'weight' => 15, 'gate' => 'desk', 'url' => $today,
                'actions' => [$look ? Line::link(translate('Check and accept'), $today) : Line::button(translate('Accept'), route('bus-partner.bookings.accept', $b->id)),
                    $look ? null : Line::link(translate('See or decline'), $today), Line::call(translate('Call the passenger'), $b->phone ?: $b->customer?->phone)],
            ]);
        })->values()->all();
        if ($rows->count() > self::EACH) {
            $n = self::waiting($agency)->count() - self::EACH;
            $out[] = Line::make('seats_more', 'all', Line::NOW, ['title' => translate(key: '{n} more seat requests', replace: ['n' => $n]), 'count' => $n, 'icon' => 'bi-ticket-perforated', 'weight' => 14, 'gate' => 'desk', 'url' => $today]);
        }
        return $out;
    }

    private static function paying(BusAgency $agency): array
    {
        return BusBooking::with(['tickets', 'departure.destination', 'customer'])->where('agency_id', $agency->id)->where('status', BusBooking::ACCEPTED)->orderBy('pay_by')->limit(self::EACH)->get()
            ->map(fn(BusBooking $b) => Line::make('paying', $b->id, Line::PROGRESS, [
                'title' => translate(key: '{name} pays for {n} seat(s)', replace: ['name' => self::booker($b), 'n' => $b->tickets->count()]),
                'text' => implode(' · ', array_filter([self::label($b->departure), self::seats($b)])), 'money' => $b->amount,
                'icon' => 'bi-phone', 'since' => $b->accepted_at, 'by' => $b->pay_by, 'by_text' => translate('to pay'), 'weight' => 4, 'gate' => 'desk', 'url' => route('bus-partner.today'),
            ]))->all();
    }

    /** The sheets have an alarm of their own on every page, so the button only counts them. */
    private static function paper(BusAgency $agency): array
    {
        if (!PaperService::on($agency)) {
            return [];
        }
        $state = self::shown($agency)['paper'];
        $buses = array_unique(array_merge(array_column($state['todo'], 'departure'), array_column($state['checks'], 'departure')));
        $n = count($state['todo']) + count($state['checks']);
        return !$n ? [] : [Line::make('paper', 'all', Line::NOW, ['title' => translate(key: 'Paper sheet: {n} to do now', replace: ['n' => $n]), 'text' => implode(', ', array_slice($buses, 0, 3)),
            'count' => $n, 'icon' => 'bi-pencil-square', 'weight' => 11, 'gate' => 'desk', 'url' => route('bus-partner.paper')])];
    }

    private static function buses(BusAgency $agency): array
    {
        $deps = BusDeparture::with(['destination', 'vehicle'])->where('agency_id', $agency->id)->whereIn('status', BusDeparture::OPEN)
            ->whereBetween('date', [today()->toDateString(), today()->addDay()->toDateString()])->orderBy('date')->orderBy('time')->get();
        $near = $deps->filter(fn(BusDeparture $d) => $d->vehicle_id && $d->leavesAt()->lte(now()->addMinutes(self::BOARD_BEFORE_MINUTES)))->take(self::EACH);
        $seats = $near->isEmpty() ? collect() : BusTicket::whereIn('departure_id', $near->pluck('id'))->whereIn('status', [BusTicket::VALID, BusTicket::BOARDED])
            ->selectRaw('departure_id, status, count(*) as n')->groupBy('departure_id', 'status')->get();
        $out = [];
        foreach ($near as $d) {
            $on = (int)$seats->where('departure_id', $d->id)->where('status', BusTicket::BOARDED)->sum('n');
            $sold = $on + (int)$seats->where('departure_id', $d->id)->where('status', BusTicket::VALID)->sum('n');
            $gone = $d->leavesAt()->lte(now()->subMinutes(self::GONE_AFTER_MINUTES));
            $page = route('bus-partner.boarding', ['departure' => $d->id]);
            $out[] = Line::make($gone ? 'gone' : 'board', $d->id, $gone ? Line::NOW : Line::PROGRESS, [
                'title' => translate(key: $gone ? '{bus} should have left' : ($d->status === BusDeparture::BOARDING ? '{bus} is boarding' : '{bus} leaves soon'), replace: ['bus' => PaperService::label($d)]),
                'text' => implode(' · ', array_filter([translate(key: '{on} of {sold} on board', replace: ['on' => $on, 'sold' => $sold]), $d->vehicle?->registration,
                    $gone ? translate('Mark it as gone, or give the new time: passengers are told.') : null])),
                'icon' => 'bi-bus-front', 'by' => $d->leavesAt(), 'by_text' => translate('to leave'), 'ring' => $gone ? Line::CHIME : 0, 'weight' => $gone ? 9 : 6, 'gate' => 'board', 'url' => $page,
                'actions' => [$d->status === BusDeparture::SCHEDULED && !$gone ? Line::button(translate('Start boarding'), route('bus-partner.boarding.start', $d->id)) : null, Line::link($gone ? translate('Gone or late') : translate('Scan tickets'), $page)],
            ]);
        }
        foreach ($deps->filter(fn(BusDeparture $d) => !$d->vehicle_id && $d->leavesAt()->isFuture())->take(self::EACH) as $d) {
            $today = $d->date->isToday();
            $out[] = Line::make('no_bus', $d->id, $today ? Line::NOW : Line::LATER, [
                'title' => translate(key: 'No bus chosen: {bus}', replace: ['bus' => PaperService::label($d)]), 'text' => translate('Nobody can book it until it has a bus.'),
                'icon' => 'bi-exclamation-triangle', 'by' => $today ? $d->leavesAt() : null, 'by_text' => translate('to leave'), 'weight' => $today ? 8 : 3, 'gate' => 'manager', 'url' => route('bus-partner.departures'),
            ]);
        }
        return $out;
    }

    private static function refunds(BusAgency $agency): array
    {
        return BusBooking::with(['customer', 'tickets', 'departure.destination'])->where('agency_id', $agency->id)->where('refund_status', 'due')->orderBy('refund_due_by')->limit(self::EACH)->get()
            ->map(fn(BusBooking $b) => Line::make('bus_refund', $b->id, Line::NOW, [
                'title' => translate(key: 'Send the refund of {name}', replace: ['name' => self::booker($b)]),
                'text' => implode(' · ', array_filter([self::label($b->departure), $b->code, translate('By Mobile Money, then type the reference')])),
                'money' => (float)$b->refund_owed ?: (float)$b->refund_amount, 'icon' => 'bi-arrow-counterclockwise', 'by' => $b->refund_due_by, 'by_text' => translate('to send'),
                'ring' => Line::CHIME, 'weight' => 8, 'gate' => 'manager', 'url' => route('bus-partner.today'),
            ]))->all();
    }

    private static function closures(BusAgency $agency): array
    {
        $out = BusClosure::where('agency_id', $agency->id)->where('status', BusClosure::ACTIVE)->where('outcome', BusClosure::AT_RISK)->orderBy('decide_by')->limit(3)->get()
            ->map(fn(BusClosure $c) => Line::make('closure', $c->id, Line::NOW, [
                'title' => translate(key: '{what}: do the buses go or not?', replace: ['what' => ClosureService::kindLabel($c->kind)]), 'text' => translate('Not decided in time, passengers are moved to the next bus.'),
                'icon' => 'bi-sign-stop', 'by' => $c->decide_by, 'by_text' => translate('to decide'), 'ring' => Line::CHIME, 'weight' => 10, 'gate' => 'manager', 'url' => route('bus-partner.closures.show', $c->id),
            ]))->all();
        foreach (app(ClosureService::class)->suggestions($agency)->take(2) as $area) {
            $out[] = Line::make('area', $area->id, Line::NOW, ['title' => translate('E-Ride paused the area around your agency: do your buses go?'),
                'text' => $area->ends_at ? translate(key: 'until {time}', replace: ['time' => $area->ends_at->translatedFormat('D j M, H:i')]) : null,
                'icon' => 'bi-sign-stop', 'weight' => 9, 'gate' => 'manager', 'url' => route('bus-partner.today')]);
        }
        return $out;
    }

    private static function agency(BusAgency $agency): array
    {
        $out = [];
        if ($agency->online_paused_at) {
            $out[] = Line::make('app_paused', $agency->id, Line::NOW, ['title' => translate('Sales in the app are paused'),
                'text' => $agency->online_pause_auto ? translate('Two requests in a row got no answer, so E-Ride paused them. Passengers cannot ask for seats until you resume.') : translate('Passengers cannot ask for seats until you resume. Your counter keeps working.'),
                'icon' => 'bi-pause-circle', 'since' => $agency->online_paused_at, 'weight' => 8, 'gate' => 'desk', 'url' => route('bus-partner.today'),
                // With a paper copy the sheets are checked first, from the bar on top of every page.
                'actions' => [PaperService::on($agency) ? null : Line::button(translate('Resume app sales'), route('bus-partner.paper.resume'))]]);
        }
        if ($agency->status === BusAgency::PAUSED) {
            $out[] = Line::make('stopped', $agency->id, Line::NOW, ['title' => translate('E-Ride paused your online booking'), 'text' => $agency->pause_note, 'icon' => 'bi-slash-circle', 'weight' => 9, 'gate' => 'manager', 'url' => route('bus-partner.payments')]);
        } elseif (!$agency->paymentsReady()) {
            $company = $agency->company_id && $agency->company?->collectsMoney();
            $out[] = Line::make('no_fapshi', $agency->id, Line::NOW, ['title' => translate('Passengers cannot pay you yet'), 'text' => $company ? translate('Your head office has to connect its Fapshi account.') : translate('Connect your Fapshi account and test it.'),
                'icon' => 'bi-phone-vibrate', 'weight' => 7, 'gate' => 'manager', 'url' => route('bus-partner.payments')]);
        }
        // A statement the head office pays for all branches is not this manager's.
        $due = BusStatement::where('agency_id', $agency->id)->where('status', BusStatement::DUE)->whereNull('company_statement_id')->where('total', '>', 0)->orderBy('due_on')->limit(3)->get();
        foreach ($due as $s) {
            $late = $s->due_on->lt(today());
            $out[] = Line::make('bus_statement', $s->id, $late ? Line::NOW : Line::LATER, [
                'title' => translate(key: $late ? 'Your E-Ride statement of {month} is late' : 'An E-Ride statement to pay: {month}', replace: ['month' => $s->month->translatedFormat('F')]),
                'text' => $late ? translate(key: 'Online booking pauses {n} days after the date.', replace: ['n' => BusSettings::all()['late_pause_days']]) : null,
                'icon' => 'bi-receipt', 'by' => $s->due_on->copy()->endOfDay(), 'by_text' => translate('to pay'), 'money' => $s->total, 'weight' => $late ? 7 : 3, 'gate' => 'manager', 'url' => route('bus-partner.payments')]);
        }
        return $out;
    }

    // ------------------------------------------------------------ what E-Ride noticed

    private static function tips(BusAgency $agency): array
    {
        $out = [];
        // Close to the share of refused or unanswered requests that pauses an agency (StatementService::pauseDecliners).
        $limit = BusSettings::all()['decline_pause_pct'];
        $asked = BusBooking::where('agency_id', $agency->id)->where('source', BusBooking::APP)->where('created_at', '>=', now()->subDays(30))->where('status', '!=', BusBooking::REQUESTED)
            ->selectRaw('sum(accepted_at is not null or status in (?, ?)) as total, sum(status = ? or (status = ? and accepted_at is null)) as failed', [BusBooking::DECLINED, BusBooking::EXPIRED, BusBooking::DECLINED, BusBooking::EXPIRED])->first();
        $pct = $asked->total >= 6 ? (int)round($asked->failed / $asked->total * 100) : 0;
        if ($limit > 0 && $pct >= $limit * .6 && $agency->status === BusAgency::LIVE) {
            $out[] = ['id' => 'declines:' . $agency->id . ':' . now()->format('md') . ':' . $pct, 'icon' => 'bi-telephone-x', 'gate' => 'desk', 'url' => null, 'actions' => [],
                'text' => translate(key: '{pct}% of the seat requests of the last 30 days were declined or not answered. Above {limit}%, online booking pauses.', replace: ['pct' => $pct, 'limit' => $limit])];
        }
        // Full, and people still wait for a seat: another bus would fill.
        $wait = BusWaitlist::whereIn('departure_id', BusDeparture::where('agency_id', $agency->id)->whereIn('status', BusDeparture::OPEN)->where('date', '>=', today()->toDateString())->select('id'))
            ->selectRaw('departure_id, count(*) as n')->groupBy('departure_id')->orderByDesc('n')->first();
        if ($wait && $wait->n >= 4 && ($d = BusDeparture::with('destination')->find($wait->departure_id))) {
            $out[] = ['id' => 'waitlist:' . $d->id . ':' . intdiv($wait->n, 4), 'icon' => 'bi-people', 'gate' => 'manager', 'url' => route('bus-partner.departures'), 'actions' => [],
                'text' => translate(key: '{n} people wait for a seat on {bus}. An extra bus could take them.', replace: ['n' => $wait->n, 'bus' => PaperService::label($d)])];
        }
        // The same hour, full again and again.
        $full = BusDeparture::with('destination')->where('agency_id', $agency->id)->where('status', BusDeparture::DEPARTED)->where('date', '>=', today()->subDays(14)->toDateString())->where('capacity', '>', 0)
            ->withCount(['tickets as rode' => fn($q) => $q->where('status', BusTicket::BOARDED)])->get()->filter(fn($d) => $d->rode >= $d->capacity)
            ->groupBy(fn($d) => substr((string)$d->time, 0, 5) . '|' . $d->destination_id)->sortByDesc(fn($g) => $g->count())->first();
        if ($full && $full->count() >= 4) {
            $time = substr((string)$full->first()->time, 0, 5);
            $out[] = ['id' => 'full:' . $agency->id . ':' . now()->format('oW') . ':' . $time, 'icon' => 'bi-graph-up-arrow', 'gate' => 'manager', 'url' => route('bus-partner.departures'), 'actions' => [],
                'text' => translate(key: 'The {time} to {city} left full {n} times in two weeks. Think of a second bus at that hour.', replace: ['time' => $time, 'city' => $full->first()->destination?->city, 'n' => $full->count()])];
        }
        return $out;
    }

    // ------------------------------------------------------------ words

    private static function booker(BusBooking $b): string
    {
        return Line::name($b->customer) ?: (string)$b->tickets->first()?->passenger_name ?: translate('A passenger');
    }

    private static function seats(BusBooking $b): ?string
    {
        $seats = $b->tickets->pluck('seat')->filter()->sortBy(fn($s) => (int)$s)->implode(', ');
        return $seats === '' ? null : translate(key: 'Seats {seats}', replace: ['seats' => $seats]);
    }

    private static function label(?BusDeparture $d): ?string
    {
        return $d ? PaperService::label($d) . ' · ' . ScheduleService::classLabel($d->class) : null;
    }
}
