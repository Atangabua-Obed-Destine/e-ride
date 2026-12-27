<?php

namespace App\StaffActivity;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Modules\AdminModule\Lib\AdminNav;
use Modules\AdminModule\Lib\BusinessPulse;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusBooking;
use Modules\BusManagement\Entities\BusCompany;
use Modules\BusManagement\Entities\BusCompanyStaff;
use Modules\BusManagement\Entities\BusCompanyStatement;
use Modules\BusManagement\Entities\BusDeparture;
use Modules\BusManagement\Entities\BusStaff;
use Modules\BusManagement\Entities\BusStatement;
use Modules\BusManagement\Entities\BusTicket;
use Modules\BusManagement\Lib\PortalMenu;
use Modules\BusManagement\Service\CompanyReportService;
use Modules\BusManagement\Service\PaperService;
use Modules\BusManagement\Service\StatementService;
use Modules\HotelManagement\Entities\Hotel;
use Modules\HotelManagement\Entities\HotelInquiry;
use Modules\HotelManagement\Entities\HotelRoom;
use Modules\HotelManagement\Entities\HotelRoomType;
use Modules\HotelManagement\Entities\HotelStaff;
use Modules\HotelManagement\Entities\HotelStay;
use Modules\HotelManagement\Service\InquiryService;
use Modules\HotelManagement\Service\StayService;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreItem;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreStaff;
use Modules\StoreManagement\Entities\StoreStatement;
use Modules\StoreManagement\Lib\StoreMoney;

/**
 * What "Ask E-Ride" knows for each panel: the questions a team asks every day, each answered from E-Ride's own
 * numbers in one or two sentences, and the pages of the panel. Only what this person may see is handed out,
 * so neither the ready answers nor the AI can say more than their own pages. No customer's name or phone.
 *
 * A fact: ['id', 'ask' (the question, as a button), 'say' => fn(): string, 'url' (its page)].
 * A page: ['title', 'url', 'about' (plain words)].
 */
class Facts
{
    private static function fact(string $id, string $ask, callable $say, ?string $url = null): array
    {
        return ['id' => $id, 'ask' => $ask, 'say' => $say, 'url' => $url];
    }

    private static function money(float|int|null $amount): string
    {
        return (string)getCurrencyFormat((float)$amount);
    }

    // ------------------------------------------------------------ restaurants and shops

    public static function store(Store $store, ?StoreStaff $staff): array
    {
        $may = fn(string $gate) => StorePanel::may($gate, $staff);
        $ids = StorePanel::kitchens($store);
        $out = [];
        if ($may('partner.orders')) {
            $out[] = self::fact('late', translate('Which orders are late?'), function () use ($ids) {
                $late = StoreOrder::whereIn('store_id', $ids)->where(fn($q) => $q
                    ->where(fn($w) => $w->where('status', StoreOrder::ACCEPTED)->whereNull('ready_told_at')->where('ready_at', '<', now()))
                    ->orWhere(fn($w) => $w->where('status', StoreOrder::RIDER_REQUESTED)->where('rider_attempts', '>=', 3)))->orderBy('ready_at')->get(['ref_id', 'status', 'ready_at']);
                $cooking = StoreOrder::whereIn('store_id', $ids)->where('status', StoreOrder::ACCEPTED)->count();
                if ($late->isEmpty()) {
                    return $cooking ? translate(key: 'No order is late. In the kitchen now: {n}.', replace: ['n' => $cooking]) : translate('No order is late, and the kitchen is free.');
                }
                return translate(key: 'Late now: {n}. {list}.', replace: ['n' => $late->count(), 'list' => $late->take(5)->map(fn($o) => '#' . $o->ref_id . ' (' . ($o->status === StoreOrder::ACCEPTED
                    ? Line::low(translate(key: 'ready {n} min ago by your word', replace: ['n' => (int)$o->ready_at->diffInMinutes(now())])) : Line::low(translate('no rider yet'))) . ')')->implode(', ')]);
            }, route('partner.orders'));
            $out[] = self::fact('today', translate('How is today going?'), function () use ($ids, $may) {
                $o = StoreOrder::whereIn('store_id', $ids)->where('placed_at', '>=', today())->get(['status', 'items_subtotal', 'cancelled_by']);
                if ($o->isEmpty()) {
                    return translate('No order yet today.');
                }
                $done = $o->where('status', StoreOrder::DELIVERED);
                $say = translate(key: 'Orders today: {n}. Delivered: {done}. Under way: {way}. Refused or cancelled: {no}.', replace: ['n' => $o->count(), 'done' => $done->count(),
                    'way' => $o->whereNotIn('status', StoreOrder::FINAL)->count(), 'no' => $o->whereIn('status', [StoreOrder::REJECTED, StoreOrder::CANCELLED, StoreOrder::EXPIRED])->count()]);
                return $may('partner.earnings') ? $say . ' ' . translate(key: 'Items sold: {sum}.', replace: ['sum' => self::money($done->sum('items_subtotal'))]) : $say;
            }, route('partner.orders.history'));
        }
        if ($may('partner.earnings')) {
            $out[] = self::fact('week', translate('Is this week better than the last?'), function () use ($ids) {
                $sum = fn(Carbon $from, Carbon $to) => StoreOrder::whereIn('store_id', $ids)->where('status', StoreOrder::DELIVERED)->whereBetween('delivered_at', [$from, $to])->selectRaw('count(*) as n, coalesce(sum(items_subtotal), 0) as s')->toBase()->first();
                $now = $sum(now()->subDays(7), now());
                $before = $sum(now()->subDays(14), now()->subDays(7));
                return translate(key: 'Orders delivered in the last 7 days: {n}, worth {sum}. In the 7 days before: {m}, worth {before}.', replace: ['n' => $now->n, 'sum' => self::money($now->s), 'm' => $before->n, 'before' => self::money($before->s)]);
            }, route('partner.earnings'));
            $out[] = self::fact('best', translate('What sells best?'), function () use ($ids) {
                $best = \Illuminate\Support\Facades\DB::table('store_order_items as i')->join('store_orders as o', 'o.id', '=', 'i.store_order_id')->whereIn('o.store_id', $ids)->where('o.status', StoreOrder::DELIVERED)
                    ->where('o.delivered_at', '>=', now()->subDays(30))->selectRaw('i.name, sum(i.quantity) as n')->groupBy('i.name')->orderByDesc('n')->limit(5)->get();
                return $best->isEmpty() ? translate('Nothing was delivered in the last 30 days.') : translate(key: 'Most sold in 30 days: {list}.', replace: ['list' => $best->map(fn($b) => $b->name . ' (' . (int)$b->n . ')')->implode(', ')]);
            }, route('partner.earnings'));
        }
        if ($may('partner.menu')) {
            $out[] = self::fact('sold_out', translate('What is sold out now?'), function () use ($store) {
                $kitchens = $store->isBranch() ? collect([$store]) : $store->kitchens();
                $items = StoreItem::with('category')->where('store_id', $store->brand()->id)->where('is_available', 1)->get();
                $list = [];
                foreach ($kitchens as $k) {
                    $states = $k->stateMap();
                    $gone = $items->filter(fn($i) => $i->menuState(now(), $states->get($i->id)) === StoreItem::SOLD_OUT)->pluck('name');
                    $gone->isEmpty() || $list[] = ($kitchens->count() > 1 ? ($k->branch_name ?: $k->name) . ': ' : '') . $gone->take(8)->implode(', ');
                }
                return $list ? translate(key: 'Sold out now: {list}.', replace: ['list' => implode('; ', $list)]) : translate('Nothing is marked sold out.');
            }, route('partner.menu'));
        }
        if ($may('owner') && !$store->isBranch()) {
            $out[] = self::fact('owed', translate('How much do we owe E-Ride?'), function () use ($store) {
                $o = StoreMoney::owed($store);
                if ($o['total'] <= 0) {
                    return translate('You owe E-Ride nothing now.');
                }
                $next = StoreStatement::where('store_id', $store->id)->where('status', StoreStatement::DUE)->orderBy('due_at')->first();
                return implode(' ', array_filter([translate(key: 'You owe E-Ride {sum}: {due} on statements and {rest} on orders that are not on a statement yet.', replace: ['sum' => self::money($o['total']), 'due' => self::money($o['due']), 'rest' => self::money($o['unbilled'])]),
                    $next ? translate(key: 'Next to pay: {sum}, before {date}.', replace: ['sum' => self::money($next->amount), 'date' => $next->due_at->translatedFormat('D j M')]) : null]));
            }, route('partner.payments') . '#owed');
        }
        return $out;
    }

    public static function storePages(Store $store, ?StoreStaff $staff): array
    {
        $pages = [['partner.orders', 'Orders', 'the live board: confirm, ready, codes, refuse'], ['partner.orders.history', 'Past orders', 'every order before today'], ['partner.menu', 'Menu', 'dishes, items, prices, photos, sold out, categories, days'],
            ['partner.store', 'Store', 'opening hours, description, logo, preparation time, delivery, minimum order, open or closed'], ['partner.riders', 'My riders', 'own riders who deliver'],
            ['partner.earnings', 'Earnings', 'sales, best sellers, payouts'], ['partner.payments', 'Payments', 'Fapshi account, what is owed to E-Ride, statements'], ['partner.refunds', 'Refunds', 'answer and send refunds'],
            ['partner.share', 'Share', 'link, QR code, pictures for WhatsApp and Facebook'], ['partner.team', 'Team', 'add staff, roles and rights']];
        $owner = ['partner.team', 'partner.payments'];
        return self::pages(array_filter($pages, fn($p) => StorePanel::may(in_array($p[0], $owner, true) ? 'owner' : $p[0], $staff)));
    }

    // ------------------------------------------------------------ hotels

    public static function hotel(Hotel $hotel, HotelStaff $staff): array
    {
        $out = [self::fact('free', translate('Which rooms are free tonight?'), function () use ($hotel) {
            $free = app(StayService::class)->freeCounts($hotel, today(), today()->addDay());
            $types = HotelRoomType::where('hotel_id', $hotel->id)->where('active', true)->orderBy('sort')->get(['id', 'name']);
            if ($types->isEmpty()) {
                return translate('There is no room type yet.');
            }
            $list = $types->map(fn($t) => $t->name . ': ' . (array_key_exists((string)$t->id, $free) && $free[(string)$t->id] === null ? translate('not known') : (int)($free[(string)$t->id] ?? 0)))->implode(', ');
            $dirty = $hotel->usesPos() ? 0 : HotelRoom::where('hotel_id', $hotel->id)->where('active', true)->where('state', HotelRoom::TO_CLEAN)->count();
            return translate(key: 'Free tonight: {list}.', replace: ['list' => $list]) . ($dirty ? ' ' . translate(key: 'To clean first: {n}.', replace: ['n' => $dirty]) : '');
        }, route('hotel-partner.rooms'))];
        $out[] = self::fact('today', translate('Who arrives and leaves today?'), function () use ($hotel) {
            $n = fn(array $status, string $day) => HotelStay::where('hotel_id', $hotel->id)->whereIn('status', $status)->where($day, today()->toDateString())->count();
            return translate(key: 'Arriving today: {in}. Leaving today: {out}. Rooms kept for a guest on the way: {kept}. In the house: {here}.', replace: ['in' => $n([HotelStay::BOOKED], 'check_in'), 'out' => $n([HotelStay::IN_HOUSE], 'check_out'),
                'kept' => HotelStay::where('hotel_id', $hotel->id)->where('status', HotelStay::KEPT)->count(), 'here' => HotelStay::where('hotel_id', $hotel->id)->where('status', HotelStay::IN_HOUSE)->count()]);
        }, route('hotel-partner.rooms'));
        $out[] = self::fact('answers', translate('How fast do we answer guests?'), function () use ($hotel) {
            $minutes = InquiryService::answerMinutes($hotel);
            $wait = HotelInquiry::where('hotel_id', $hotel->id)->whereIn('status', HotelInquiry::ACTIVE)->where('unread_hotel', '>', 0)->count();
            return ($minutes === null ? translate('Not enough answers yet to say.') : translate(key: 'Your first answer takes about {n} min.', replace: ['n' => $minutes])) . ' ' . translate(key: 'Waiting for an answer now: {n}.', replace: ['n' => $wait]);
        }, route('hotel-partner.inbox'));
        $out[] = self::fact('week', translate('How was the last week?'), function () use ($hotel) {
            $asked = HotelInquiry::where('hotel_id', $hotel->id)->where('created_at', '>=', now()->subDays(7))->get(['first_answer_at', 'close_reason']);
            $stays = HotelStay::where('hotel_id', $hotel->id)->where('source', HotelStay::ERIDE)->where('created_at', '>=', now()->subDays(7))->get(['status', 'arrived_at']);
            return translate(key: 'In 7 days: {n} guests asked, {no} have no answer yet, {full} found no free room, {in} arrived through E-Ride.', replace: ['n' => $asked->count(), 'no' => $asked->whereNull('first_answer_at')->count(),
                'full' => $asked->where('close_reason', 'full')->count(), 'in' => $stays->whereNotNull('arrived_at')->count()]);
        }, route('hotel-partner.inbox'));
        return $out;
    }

    public static function hotelPages(Hotel $hotel, HotelStaff $staff): array
    {
        $manager = $staff->role === HotelStaff::MANAGER;
        return self::pages(array_filter([['hotel-partner.rooms', 'Rooms', 'rooms today, arrived, left, clean, out of order'], ['hotel-partner.inbox', 'Inbox', 'guests\' questions, price, keep a room'],
            ['hotel-partner.nights', 'Coming nights', 'bookings ahead, add a booking'], $manager ? ['hotel-partner.setup', 'Setup', 'room types, photos, room numbers, reception phone, answer hours, staff'] : null]));
    }

    // ------------------------------------------------------------ bus agencies

    public static function bus(BusAgency $agency, BusStaff $staff): array
    {
        $manager = $staff->role === BusStaff::MANAGER;
        $desk = $manager || $staff->role === BusStaff::COUNTER;
        $money = $manager || $staff->role === BusStaff::ACCOUNTANT;
        $out = [self::fact('next', translate('Which buses leave next?'), function () use ($agency) {
            $deps = BusDeparture::with(['destination', 'vehicle'])->where('agency_id', $agency->id)->whereIn('status', BusDeparture::OPEN)->whereBetween('date', [today()->toDateString(), today()->addDay()->toDateString()])
                ->orderBy('date')->orderBy('time')->limit(12)->get()->filter(fn($d) => $d->leavesAt()->gt(now()->subMinutes(30)))->take(3);
            if ($deps->isEmpty()) {
                return translate('No bus leaves today or tomorrow.');
            }
            $taken = BusTicket::whereIn('departure_id', $deps->pluck('id'))->whereIn('status', [BusTicket::HELD, BusTicket::VALID, BusTicket::BOARDED])->selectRaw('departure_id, count(*) as n')->groupBy('departure_id')->pluck('n', 'departure_id');
            return $deps->map(fn($d) => ($d->leavesAt()->isToday() ? '' : translate('Tomorrow') . ' ') . PaperService::label($d) . ': ' . Line::low(translate(key: 'seats taken {n} of {all}', replace: ['n' => (int)($taken[$d->id] ?? 0), 'all' => (int)$d->capacity]))
                . ($d->vehicle_id ? '' : ', ' . Line::low(translate('no bus chosen'))))->implode('. ') . '.';
        }, route('bus-partner.departures'))];
        if ($desk) {
            $out[] = self::fact('today', translate('How is today going?'), function () use ($agency) {
                $c = app(CompanyReportService::class)->today(collect([$agency]))['branches'][0];
                return translate(key: 'Today: {n} departures, {left} left. Seats sold: {sold} of {all}. Requests to answer: {ask}. Waiting for payment: {pay}.', replace: ['n' => $c['departures'], 'left' => $c['left'],
                    'sold' => $c['app'] + $c['counter'] + $c['boarded'], 'all' => $c['capacity'], 'ask' => $c['requests'], 'pay' => $c['awaiting']]);
            }, route('bus-partner.today'));
        }
        if ($money) {
            $out[] = self::fact('taken', translate('How much did we take today?'), function () use ($agency) {
                $b = BusBooking::where('agency_id', $agency->id)->where('paid_at', '>=', today())->get(['source', 'amount', 'refund_amount']);
                $sum = fn($rows) => $rows->sum(fn($x) => (float)$x->amount - (float)$x->refund_amount);
                return translate(key: 'Taken today: {sum}. From the app: {app}. At the counter: {counter}.', replace: ['sum' => self::money($sum($b)), 'app' => self::money($sum($b->where('source', BusBooking::APP))), 'counter' => self::money($sum($b->where('source', BusBooking::COUNTER)))]);
            }, $manager ? route('bus-partner.payments') : null);
            $out[] = self::fact('week', translate('Is this week better than the last?'), function () use ($agency) {
                $sum = fn(Carbon $from, Carbon $to) => (float)BusBooking::where('agency_id', $agency->id)->whereBetween('paid_at', [$from, $to])->selectRaw('sum(amount - coalesce(refund_amount, 0)) as s')->value('s');
                return translate(key: 'Taken in the last 7 days: {sum}. In the 7 days before: {before}.', replace: ['sum' => self::money($sum(now()->subDays(7), now())), 'before' => self::money($sum(now()->subDays(14), now()->subDays(7)))]);
            }, $manager ? route('bus-partner.payments') : null);
        }
        if ($manager) {
            $out[] = self::fact('owed', translate('How much do we owe E-Ride?'), function () use ($agency) {
                $due = BusStatement::where('agency_id', $agency->id)->whereNull('company_statement_id')->where('status', BusStatement::DUE)->orderBy('due_on')->get();
                $month = app(StatementService::class)->totals($agency, today())['total'];
                $say = $due->isEmpty() ? translate('No statement to pay now.') : translate(key: 'To pay E-Ride: {sum}, before {date}.', replace: ['sum' => self::money($due->sum('total')), 'date' => Carbon::parse($due->first()->due_on)->translatedFormat('D j M')]);
                return $say . ' ' . translate(key: 'This month\'s commission so far: {sum}.', replace: ['sum' => self::money($month)]) . ($agency->company_id ? ' ' . translate('Your head office may pay it for all branches.') : '');
            }, route('bus-partner.payments'));
        }
        return $out;
    }

    public static function busPages(BusAgency $agency, BusStaff $staff): array
    {
        return self::menu(PortalMenu::flat(PortalMenu::branch($agency, $staff->role)), ['bus-partner.today' => 'seat requests, refunds to send, pause app sales', 'bus-partner.sell' => 'sell a ticket at the counter', 'bus-partner.boarding' => 'scan tickets, delay, departed',
            'bus-partner.departures' => 'weekly timetable, add or cancel a departure, choose the bus', 'bus-partner.destinations' => 'cities, prices, drop points', 'bus-partner.fleet' => 'buses and seat plans', 'bus-partner.payments' => 'Fapshi, statements to E-Ride, refunds',
            'bus-partner.staff' => 'add staff, booking rules', 'bus-partner.share' => 'link, QR code and pictures']);
    }

    // ------------------------------------------------------------ bus companies

    /** @param Collection<BusAgency> $branches the branches this person may see */
    public static function company(BusCompany $company, BusCompanyStaff $staff, Collection $branches): array
    {
        $money = in_array($staff->role, [BusCompanyStaff::DIRECTOR, BusCompanyStaff::ACCOUNTANT], true);
        $today = null;
        $read = function () use (&$today, $branches) {
            return $today ??= app(CompanyReportService::class)->today($branches);
        };
        $out = [self::fact('today', translate('How is today going?'), function () use ($read) {
            $t = $read()['totals'];
            $say = translate(key: 'Today in your branches: {n} departures, {sold} of {all} seats sold, {ask} requests to answer.', replace: ['n' => $t['departures'], 'sold' => $t['sold'], 'all' => $t['capacity'], 'ask' => $t['requests']]);
            $paused = collect($read()['branches'])->whereNotNull('paused')->pluck('name');
            return $say . ($paused->isEmpty() ? '' : ' ' . translate(key: 'App sales paused: {list}.', replace: ['list' => $paused->take(6)->implode(', ')]));
        }, route('bus-company.overview'))];
        $out[] = self::fact('branches', translate('Which branch fills its buses best?'), function () use ($read) {
            $rows = collect($read()['branches'])->where('capacity', '>', 0)->map(fn($c) => ['name' => $c['name'], 'pct' => (int)round(100 * ($c['app'] + $c['counter'] + $c['boarded']) / $c['capacity'])])->sortByDesc('pct')->values();
            return $rows->isEmpty() ? translate('No bus leaves today.') : translate(key: 'Seats sold today: {list}.', replace: ['list' => $rows->take(8)->map(fn($r) => $r['name'] . ' ' . $r['pct'] . '%')->implode(', ')]);
        }, route('bus-company.reports'));
        $out[] = self::fact('answers', translate('Which branch answers slowly?'), function () use ($branches) {
            $rows = BusBooking::whereIn('agency_id', $branches->pluck('id'))->where('source', BusBooking::APP)->where('created_at', '>=', now()->subDays(7))
                ->selectRaw("agency_id, count(*) as asked, sum(case when status = 'expired' and accepted_at is null then 1 else 0 end) as missed, avg(case when accepted_at is not null then timestampdiff(second, created_at, accepted_at) end) as secs")
                ->groupBy('agency_id')->toBase()->get()->sortByDesc(fn($r) => [(int)$r->missed, (float)$r->secs]);
            return $rows->isEmpty() ? translate('No seat request in the last 7 days.') : translate(key: 'Last 7 days: {list}.', replace: ['list' => $rows->take(6)->map(fn($r) => $branches->firstWhere('id', $r->agency_id)?->branchLabel() . ' '
                . ($r->secs === null ? '' : Line::low(translate(key: 'about {n} min', replace: ['n' => max(1, (int)round($r->secs / 60))])) . ', ') . translate(key: '{n} of {all} not answered', replace: ['n' => (int)$r->missed, 'all' => (int)$r->asked]))->implode('; ')]);
        }, route('bus-company.reports'));
        if ($money) {
            $out[] = self::fact('taken', translate('How much did we take today?'), function () use ($read) {
                $rows = collect($read()['branches'])->sortByDesc('total');
                return translate(key: 'Taken today: {sum}. {list}.', replace: ['sum' => self::money($read()['totals']['total']), 'list' => $rows->take(6)->map(fn($r) => $r['name'] . ' ' . self::money($r['total']))->implode(', ')]);
            }, route('bus-company.money'));
            $out[] = self::fact('owed', translate('How much do we owe E-Ride?'), function () use ($company) {
                $due = BusCompanyStatement::where('company_id', $company->id)->where('status', BusStatement::DUE)->orderBy('due_on')->get();
                return $due->isEmpty() ? translate('No statement to pay now.') : translate(key: 'To pay E-Ride: {sum}, before {date}.', replace: ['sum' => self::money($due->sum('total')), 'date' => Carbon::parse($due->first()->due_on)->translatedFormat('D j M')]);
            }, route('bus-company.money'));
        }
        return $out;
    }

    public static function companyPages(BusCompanyStaff $staff): array
    {
        return self::menu(PortalMenu::flat(PortalMenu::company($staff->role)), ['bus-company.overview' => 'every branch today', 'bus-company.branches' => 'branch details, pause app sales', 'bus-company.reports' => 'sales by branch, route, agent and day',
            'bus-company.buses' => 'buses shared between branches', 'bus-company.staff' => 'head office staff and branch managers', 'bus-company.rules' => 'booking rules of every branch', 'bus-company.money' => 'Fapshi, statements to E-Ride']);
    }

    // ------------------------------------------------------------ admin

    public static function admin(): array
    {
        $out = [self::fact('needs', translate('What should I do first?'), function () {
            $list = array_slice(BusinessPulse::attention(), 0, 5);
            return $list ? translate(key: 'Most urgent first: {list}.', replace: ['list' => implode(', ', array_map(fn($i) => translate($i['title']) . ' (' . (int)$i['count'] . ')', $list))]) : translate('Nothing waits for you.');
        }, route('admin.dashboard'))];
        if (AdminNav::allowed('trip')) {
            $out[] = self::fact('rides', translate('How are the rides today?'), function () {
                $s = BusinessPulse::snapshot();
                $card = collect($s['cards'])->firstWhere('key', 'rides') ?? collect($s['cards'])->firstWhere('key', 'trips');
                $live = $s['live'] ?? [];
                $say = translate(key: 'Now: {way} trips under way, {wait} waiting for a driver, {on} drivers online.', replace: ['way' => (int)($live['trips_ongoing'] ?? 0), 'wait' => (int)($live['trips_waiting'] ?? 0), 'on' => (int)($live['drivers_online'] ?? 0)]);
                return $say . ($card ? ' ' . translate(key: 'Today: {list}.', replace: ['list' => self::metrics($card, 'today')]) : '');
            }, route('admin.trip.index', ['all']));
        }
        $out[] = self::fact('week', translate('Is this week better than the last?'), function () {
            $rows = collect(BusinessPulse::snapshot()['cards'])->flatMap(fn($c) => $c['metrics'])->filter(fn($m) => ($m['week'] ?? null) !== null && ($m['prev'] ?? null) !== null && ($m['week'] > 0 || $m['prev'] > 0));
            $show = fn($m) => translate($m['label']) . ' ' . ($m['money'] ? self::money($m['week']) : (int)$m['week']) . ' (' . ($m['money'] ? self::money($m['prev']) : (int)$m['prev']) . ')';
            return $rows->isEmpty() ? translate('Nothing to compare yet.') : translate(key: 'Last 7 days, and the 7 days before in brackets: {list}.', replace: ['list' => $rows->map($show)->implode(', ')]);
        }, route('admin.dashboard'));
        if (AdminNav::allowed(['transaction_view', 'transaction_export'])) {
            $out[] = self::fact('earned', translate('What did E-Ride earn today?'), function () {
                $card = collect(BusinessPulse::snapshot()['cards'])->firstWhere('key', 'money');
                if (!$card) {
                    return translate('This number is not there for you.');
                }
                $sum = fn(string $when) => (float)collect($card['metrics'])->sum(fn($m) => $m[$when] ?? 0);
                $from = fn(string $when) => ($parts = self::metrics(['metrics' => array_filter($card['metrics'], fn($m) => ($m[$when] ?? 0) > 0)], $when)) === '' ? '' : ' (' . $parts . ')';
                return translate(key: 'E-Ride earned today: {sum}.', replace: ['sum' => self::money($sum('today')) . $from('today')]) . ' ' . translate(key: 'In the last 7 days: {sum}, and {before} in the 7 days before.', replace: ['sum' => self::money($sum('week')) . $from('week'), 'before' => self::money($sum('prev'))]);
            }, Route::has('admin.report.earning') ? route('admin.report.earning') : null);
        }
        if (AdminNav::allowed('store')) {
            $out[] = self::fact('food', translate('How are Food & Shops today?'), function () {
                $card = collect(BusinessPulse::snapshot()['cards'])->firstWhere('key', 'food');
                return $card ? translate(key: 'Today: {list}.', replace: ['list' => self::metrics($card, 'today')]) : translate('This number is not there for you.');
            }, route('admin.store-order.index', ['status' => 'all']));
            $out[] = self::fact('owing', translate('Which partners owe E-Ride?'), function () {
                $stores = StoreStatement::with('store')->where('status', StoreStatement::DUE)->get()->groupBy('store_id')->map(fn($g) => ['name' => $g->first()->store?->name, 'sum' => (float)$g->sum('amount'), 'late' => $g->contains(fn($s) => $s->isLate())])->filter(fn($r) => $r['name'])->sortByDesc('sum')->take(6);
                return $stores->isEmpty() ? translate('No restaurant or shop has a statement to pay.') : translate(key: 'Statements to pay: {list}.', replace: ['list' => $stores->map(fn($r) => $r['name'] . ' ' . self::money($r['sum']) . ($r['late'] ? ' (' . Line::low(translate('late')) . ')' : ''))->implode(', ')]);
            }, Route::has('admin.store-money.index') ? route('admin.store-money.index') : null);
        }
        return $out;
    }

    public static function adminPages(): array
    {
        return array_map(fn($p) => ['title' => $p['t'], 'url' => $p['u'], 'about' => trim($p['g'] . '. ' . mb_strimwidth((string)$p['w'], 0, 90, ''))], AdminNav::flat());
    }

    private static function metrics(array $card, string $when): string
    {
        return collect($card['metrics'])->map(fn($m) => Line::low(translate($m['label'])) . ' ' . ($m['money'] ? self::money($m[$when] ?? 0) : (int)($m[$when] ?? 0)))->implode(', ');
    }

    // ------------------------------------------------------------ inside

    /** @param array<array{0: string, 1: string, 2: string}> $list route, title, plain words */
    private static function pages(array $list): array
    {
        return array_values(array_map(fn($p) => ['title' => translate($p[1]), 'url' => route($p[0]), 'about' => $p[2]], array_filter($list, fn($p) => $p && Route::has($p[0]))));
    }

    private static function menu(array $links, array $about): array
    {
        return array_values(array_map(fn($l) => ['title' => $l[2], 'url' => route($l[0]), 'about' => $about[$l[0]] ?? ''], $links));
    }
}
