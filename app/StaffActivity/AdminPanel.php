<?php

namespace App\StaffActivity;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Route;
use Modules\AdminModule\Entities\AdminNotification;
use Modules\AdminModule\Lib\AdminGate;
use Modules\AdminModule\Lib\AdminNav;
use Modules\AdminModule\Lib\BusinessPulse;
use Modules\HotelManagement\Entities\HotelInquiry;
use Modules\HotelManagement\Lib\HotelSettings;
use Modules\PlaceManagement\Entities\ListingReservation;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\TripManagement\Entities\MoneyBack;
use Modules\TripManagement\Entities\SafetyAlert;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Service\DepositCases;
use Modules\ZoneManagement\Entities\SafetyArea;
use Modules\ZoneManagement\Lib\AdminCity;

/**
 * The admin's activity button: each person or order that waits right now on its own line, what waits
 * for a partner with the time it has left, and everything BusinessPulse counts. City managers and
 * limited staff see what their pages would show them, nothing more (AdminCity limits the records,
 * the gate of each line does the rest).
 */
class AdminPanel
{
    private const EACH = 8;
    /** Counted by BusinessPulse, shown here one by one. */
    private const ONE_BY_ONE = ['trips_waiting', 'food_attention', 'food_refunds', 'food_refunds_late', 'hotel_slow', 'deposit_cases', 'money_back', 'homes_problems', 'safety_areas'];

    public static function answer(object $who, ?string $seen, bool $fresh): array
    {
        $key = 'c' . AdminCity::key();
        $notes = cache()->remember('staff_activity:notes:' . $key, 8, fn() => [
            // What the bell and the shield in the top bar show: read again only when this changes.
            'bell' => (int)AdminNotification::where('is_seen', false)->count() . '.' . (int)AdminNotification::where('is_seen', false)->max('id'),
            'sos' => (int)SafetyAlert::where('status', PENDING)->count() . '.' . (string)SafetyAlert::where('status', PENDING)->max('updated_at'),
        ]);
        $answer = Board::answer('admin', $key, $who, fn() => Board::gather(self::sources()), fn(array $l) => self::may($l), fn() => self::tips(), $seen, $fresh, 8, ['marks' => $notes]);
        return $answer;
    }

    /** Whether this member of staff may open the page of this line. */
    private static function may(array $line): bool
    {
        if (!AdminNav::allowed($line['gate'] ?? null)) {
            return false;
        }
        return !AdminCity::isManager() || empty($line['url']) || AdminGate::inCity($line['url']);
    }

    /** @return array<string, callable(): array> */
    private static function sources(): array
    {
        return [
            'sos' => fn() => self::sos(),
            'trips' => fn() => self::trips(),
            'riders' => fn() => self::noRider(),
            'refunds' => fn() => self::refunds(),
            'deposits' => fn() => self::deposits(),
            'hotels' => fn() => self::hotels(),
            'homes' => fn() => self::homes(),
            'areas' => fn() => self::areas(),
            'counted' => fn() => self::counted(),
        ];
    }

    /** Up to EACH rows as lines, then one line for the rest. */
    private static function each(Builder $query, string $kind, string $more, array $moreData, callable $line): array
    {
        $rows = (clone $query)->limit(self::EACH + 1)->get();
        $out = $rows->take(self::EACH)->map($line)->filter()->values()->all();
        if ($rows->count() > self::EACH) {
            $n = $query->count() - self::EACH;
            $out[] = Line::make($kind . '_more', 'all', Line::NOW, $moreData + ['title' => translate(key: $more, replace: ['n' => $n]), 'count' => $n]);
        }
        return $out;
    }

    private static function sos(): array
    {
        return self::each(SafetyAlert::with(['sentBy', 'trip:id,ref_id,zone_id'])->where('status', PENDING)->latest(), 'sos', '{n} more safety alerts',
            ['icon' => 'bi-shield-exclamation', 'gate' => 'trip', 'url' => route('admin.safety-alert.index', ['type' => CUSTOMER]), 'weight' => 20],
            function (SafetyAlert $a) {
                $driver = $a->sentBy?->user_type === DRIVER;
                return Line::make('sos', $a->id, Line::NOW, [
                    'title' => translate(key: $driver ? 'SOS from the driver {name}' : 'SOS from {name}', replace: ['name' => Line::name($a->sentBy, translate('somebody on a trip'))]),
                    'text' => implode(' · ', array_filter([$a->trip ? translate(key: 'Trip #{ref}', replace: ['ref' => $a->trip->ref_id]) : null,
                        $a->number_of_alert > 1 ? Line::low(translate(key: 'asked {n} times', replace: ['n' => $a->number_of_alert])) : null, implode(', ', (array)$a->reason) ?: null])),
                    'icon' => 'bi-shield-exclamation', 'since' => $a->created_at, 'ring' => Line::RING, 'weight' => 20, 'gate' => 'trip',
                    'url' => $a->trip ? route('admin.trip.show', ['id' => $a->trip->id]) : route('admin.safety-alert.index', ['type' => CUSTOMER]),
                    'actions' => [Line::call($driver ? translate('Call the driver') : translate('Call the customer'), $a->sentBy?->phone)],
                ]);
            });
    }

    private static function trips(): array
    {
        return self::each(TripRequest::with(['customer', 'coordinate', 'zone:id,name'])->where('current_status', PENDING)
            ->where(fn($q) => $q->where('ride_request_type', 'regular')->orWhereNull('ride_request_type'))
            ->where('created_at', '<', now()->subMinutes(5))->oldest(), 'trip_waiting', '{n} more trips waiting for a driver',
            ['icon' => 'bi-hourglass-split', 'gate' => 'trip', 'url' => route('admin.trip.index', ['pending']), 'weight' => 8],
            fn(TripRequest $t) => Line::make('trip_waiting', $t->id, Line::NOW, [
                'title' => translate(key: $t->is_health_ride ? 'Emergency ride: no driver for {name}' : ($t->type === PARCEL ? 'Parcel: no driver for {name}' : 'No driver for {name}'),
                    replace: ['name' => Line::name($t->customer, translate('a customer'))]),
                'text' => implode(' · ', array_filter(['#' . $t->ref_id, $t->coordinate?->pickup_address, $t->zone?->name])),
                'icon' => $t->is_health_ride ? 'bi-heart-pulse' : 'bi-hourglass-split', 'since' => $t->created_at, 'weight' => $t->is_health_ride ? 16 : 8,
                'ring' => $t->is_health_ride ? Line::RING : Line::CHIME, 'gate' => 'trip', 'url' => route('admin.trip.show', ['id' => $t->id]),
                'actions' => [Line::call(translate('Call the customer'), $t->customer?->phone)],
            ]));
    }

    private static function noRider(): array
    {
        return self::each(StoreOrder::with('store.parent')->where('status', StoreOrder::RIDER_REQUESTED)->where('rider_attempts', '>=', 3)
            ->whereDoesntHave('trip', fn($t) => $t->whereNotNull('driver_id')->whereIn('current_status', [ACCEPTED, OUT_FOR_PICKUP, ONGOING, COMPLETED]))->oldest('rider_requested_at'),
            'food_no_rider', '{n} more orders without a rider',
            ['icon' => 'bi-bicycle', 'gate' => 'store', 'url' => route('admin.store-order.index', ['status' => 'attention']), 'weight' => 9],
            fn(StoreOrder $o) => Line::make('food_no_rider', $o->id, Line::NOW, [
                'title' => translate(key: 'No rider for order #{ref}', replace: ['ref' => $o->ref_id]),
                'text' => implode(' · ', array_filter([$o->store?->displayName(), Line::low(translate(key: 'called {n} times', replace: ['n' => $o->rider_attempts])), $o->drop_address])),
                'icon' => 'bi-bicycle', 'since' => $o->rider_requested_at, 'money' => $o->total, 'ring' => Line::CHIME, 'weight' => 9, 'gate' => 'store', 'url' => route('admin.store-order.show', $o->id),
                'actions' => [Line::call(translate('Call the store'), $o->store?->phone ?: $o->store?->parent?->phone), Line::call(translate('Call the customer'), $o->receiver_phone)],
            ]));
    }

    private static function refunds(): array
    {
        $with = ['order:id,ref_id', 'store.parent', 'customer'];
        $url = fn(StoreRefund $r) => route('admin.store-order.show', $r->store_order_id) . '#refund-' . $r->id;
        $text = fn(StoreRefund $r) => implode(' · ', array_filter([$r->store?->displayName(), $r->reason ? translate(StoreRefund::REASONS[$r->reason] ?? $r->reason) : translate(StoreRefund::SOURCES[$r->source] ?? '')]));
        $ref = fn(StoreRefund $r) => ['ref' => $r->order?->ref_id];
        $mine = self::each(StoreRefund::forStaff()->with($with)->oldest('updated_at'), 'food_refund', '{n} more food refunds for E-Ride',
            ['icon' => 'bi-arrow-counterclockwise', 'gate' => 'store', 'url' => route('admin.store-refund.index'), 'weight' => 7],
            fn(StoreRefund $r) => Line::make('food_refund', $r->id . ':' . $r->status, Line::NOW, [
                'title' => translate(key: match ($r->status) {
                    StoreRefund::DISPUTED => 'Order #{ref}: the refund did not arrive',
                    StoreRefund::TO_SEND => 'Order #{ref}: send the refund',
                    default => 'Order #{ref}: decide the refund',
                }, replace: $ref($r)),
                'text' => $text($r), 'icon' => 'bi-arrow-counterclockwise', 'since' => $r->updated_at, 'money' => $r->amount ?: $r->asked_amount,
                'by' => $r->status === StoreRefund::TO_SEND ? $r->send_by : null, 'by_text' => translate('to send'),
                'ring' => Line::CHIME, 'weight' => 7, 'gate' => 'store', 'url' => $url($r),
            ]));
        // The store's turn: seen here with its time, and it comes to E-Ride by itself when that is over.
        $late = self::each(StoreRefund::with($with)->where('status', StoreRefund::TO_SEND)->where('sender', StoreRefund::BY_STORE)->where('send_by', '<', now())->oldest('send_by'),
            'food_refund_late', '{n} more stores that did not send a refund',
            ['icon' => 'bi-alarm', 'gate' => 'store', 'url' => route('admin.store-refund.index', ['tab' => 'store']), 'weight' => 6],
            fn(StoreRefund $r) => Line::make('food_refund_late', $r->id, Line::NOW, [
                'title' => translate(key: '{store} did not send the refund of #{ref}', replace: $ref($r) + ['store' => $r->store?->brand()->name]),
                'text' => translate('Call the store, or let E-Ride send it.'), 'icon' => 'bi-alarm', 'since' => $r->send_by, 'money' => $r->amount,
                'weight' => 6, 'gate' => 'store', 'url' => $url($r), 'actions' => [Line::call(translate('Call the store'), $r->store?->phone ?: $r->store?->parent?->phone)],
            ]));
        $waiting = StoreRefund::with($with)->where(fn($q) => $q->where('status', StoreRefund::ASKED)
            ->orWhere(fn($w) => $w->where('status', StoreRefund::TO_SEND)->where('sender', StoreRefund::BY_STORE)->where('send_by', '>=', now())))
            ->orderBy('updated_at')->limit(self::EACH)->get()->map(fn(StoreRefund $r) => Line::make('food_refund_store', $r->id . ':' . $r->status, Line::PROGRESS, [
                'title' => translate(key: $r->status === StoreRefund::ASKED ? '{store} must answer the refund of #{ref}' : '{store} must send the refund of #{ref}', replace: $ref($r) + ['store' => $r->store?->brand()->name]),
                'text' => $text($r), 'icon' => 'bi-shop', 'by' => $r->status === StoreRefund::ASKED ? $r->answer_by : $r->send_by, 'by_text' => translate('left for the store'),
                'money' => $r->amount ?: $r->asked_amount, 'weight' => 4, 'gate' => 'store', 'url' => $url($r),
            ]))->all();
        return array_merge($mine, $late, $waiting);
    }

    private static function deposits(): array
    {
        $cases = self::each(DepositCases::toDecide()->with(['customer', 'trip:id,ref_id'])->oldest('created_at'), 'deposit_case', '{n} more deposits to decide',
            ['icon' => 'bi-shield-check', 'gate' => 'trip', 'url' => route('admin.booking-deposit.cases'), 'weight' => 6],
            fn($c) => Line::make('deposit_case', $c->id, Line::NOW, [
                'title' => translate(key: 'Decide the deposit of {name}', replace: ['name' => Line::name($c->customer, translate('a customer'))]),
                'text' => implode(' · ', array_filter([$c->trip ? translate(key: 'Trip #{ref}', replace: ['ref' => $c->trip->ref_id]) : null, $c->asked_at ? translate('The customer asks for it') : null])),
                'icon' => 'bi-shield-check', 'since' => $c->asked_at ? \Illuminate\Support\Carbon::parse($c->asked_at) : $c->created_at, 'money' => $c->amount, 'weight' => 6, 'gate' => 'trip',
                'url' => route('admin.booking-deposit.cases'),
            ]));
        $send = self::each(MoneyBack::where('status', 'pending')->oldest(), 'money_back', '{n} more deposits to send back',
            ['icon' => 'bi-phone', 'gate' => 'trip', 'url' => route('admin.booking-deposit.money-back'), 'weight' => 6],
            fn(MoneyBack $m) => Line::make('money_back', $m->id, Line::NOW, [
                'title' => translate(key: 'Send the deposit back to {name}', replace: ['name' => $m->name ?: $m->phone]),
                'text' => translate('By Mobile Money, then type the reference.'), 'icon' => 'bi-phone', 'since' => $m->created_at, 'money' => $m->amount,
                'weight' => 6, 'gate' => 'trip', 'url' => route('admin.booking-deposit.money-back'),
            ]));
        return array_merge($cases, $send);
    }

    private static function hotels(): array
    {
        return self::each(HotelInquiry::with(['hotel', 'customer'])->whereIn('status', HotelInquiry::ACTIVE)->where('unread_hotel', '>', 0)
            ->where('last_message_at', '<', now()->subHours(HotelSettings::all()['slow_hours']))->oldest('last_message_at'), 'hotel_slow', '{n} more hotel guests without an answer',
            ['icon' => 'bi-building-exclamation', 'gate' => 'place', 'url' => route('admin.hotel.index'), 'weight' => 6],
            fn(HotelInquiry $i) => Line::make('hotel_slow', $i->id, Line::NOW, [
                'title' => translate(key: '{hotel} has not answered {name}', replace: ['hotel' => $i->hotel?->name, 'name' => Line::name($i->customer, translate('a guest'))]),
                'text' => translate('Call the reception.'), 'icon' => 'bi-building-exclamation', 'since' => \Illuminate\Support\Carbon::parse($i->last_message_at),
                'weight' => 6, 'gate' => 'place', 'url' => route('admin.hotel.index'), 'actions' => [Line::call(translate('Call the reception'), $i->hotel?->reception_phone)],
            ]));
    }

    private static function homes(): array
    {
        return self::each(ListingReservation::with('listing')->where('status', 'problem')->oldest('updated_at'), 'home_problem', '{n} more home reservations with a problem',
            ['icon' => 'bi-house-exclamation', 'gate' => 'place', 'url' => route('admin.listing.reservations'), 'weight' => 6],
            fn(ListingReservation $r) => Line::make('home_problem', $r->id, Line::NOW, [
                'title' => translate(key: 'Problem with a home: {home}', replace: ['home' => $r->listing?->title ?? '#' . $r->id]),
                'text' => $r->problem_note ? mb_substr($r->problem_note, 0, 120) : null, 'icon' => 'bi-house-exclamation', 'since' => $r->updated_at, 'money' => $r->amount,
                'weight' => 6, 'ring' => Line::CHIME, 'gate' => 'place', 'url' => route('admin.listing.reservation', $r->id),
            ]));
    }

    private static function areas(): array
    {
        return self::each(SafetyArea::where('confirmed', 0)->whereNull('lifted_at')->where('ends_at', '>', now())->oldest(), 'danger_area', '{n} more danger areas to confirm',
            ['icon' => 'bi-cone-striped', 'gate' => 'zone', 'url' => route('admin.safety.index'), 'weight' => 8],
            fn(SafetyArea $a) => Line::make('danger_area', $a->id, Line::NOW, [
                'title' => translate(key: 'Danger area to confirm: {place}', replace: ['place' => $a->title ?: '#' . $a->id]), 'text' => $a->reason, 'icon' => 'bi-cone-striped',
                'since' => $a->created_at, 'by' => $a->ends_at, 'by_text' => translate('until it ends by itself'), 'weight' => 8, 'ring' => Line::CHIME, 'gate' => 'zone', 'url' => route('admin.safety.index'),
            ]));
    }

    /** Everything else BusinessPulse counts, one line per kind: the same criteria as the pages. */
    private static function counted(): array
    {
        $out = [];
        foreach (BusinessPulse::counts() as $i) {
            if (in_array($i['key'], self::ONE_BY_ONE, true) || $i['count'] <= 0 || !Route::has($i['route'])) {
                continue;
            }
            $out[] = Line::make('counted', $i['key'], $i['level'] === 1 ? Line::NOW : Line::LATER, [
                'title' => translate($i['title']), 'text' => translate($i['hint']), 'icon' => $i['icon'], 'count' => (int)$i['count'], 'weight' => [1 => 6, 2 => 4, 3 => 2][$i['level']] ?? 2,
                'tag' => $i['level'] === 2 ? translate('Today') : ($i['level'] === 3 ? translate('This week') : null), 'gate' => $i['gate'], 'url' => route($i['route'], $i['params'] ?? []),
            ]);
        }
        return $out;
    }

    // ------------------------------------------------------------ what E-Ride noticed

    private static function tips(): array
    {
        $out = [];
        // A store that keeps losing orders because nobody answers.
        $lost = StoreOrder::with('store.parent')->where('cancelled_by', 'timeout')->where('placed_at', '>=', today())->get()->groupBy('store_id')->filter(fn($g) => $g->count() >= 2)->sortByDesc(fn($g) => $g->count())->take(3);
        foreach ($lost as $storeId => $orders) {
            $store = $orders->first()->store;
            $out[] = ['id' => 'lost:' . $storeId . ':' . today()->format('md'), 'icon' => 'bi-telephone-x', 'gate' => 'store', 'url' => route('admin.store-order.index', ['status' => 'all']),
                'text' => translate(key: '{store} did not answer {n} orders today. Call them, or close the store for now.', replace: ['store' => $store?->displayName(), 'n' => $orders->count()]),
                'actions' => array_values(array_filter([Line::call(translate('Call the store'), $store?->phone ?: $store?->parent?->phone)]))];
        }
        // Customers asking where no driver is.
        $dry = TripRequest::with('zone:id,name')->where('current_status', PENDING)->where(fn($q) => $q->where('ride_request_type', 'regular')->orWhereNull('ride_request_type'))
            ->whereBetween('created_at', [now()->subMinutes(45), now()->subMinutes(4)])->whereNull('driver_id')->get(['id', 'zone_id'])->groupBy('zone_id')->filter(fn($g) => $g->count() >= 3);
        foreach ($dry as $zoneId => $trips) {
            $out[] = ['id' => 'dry:' . $zoneId . ':' . now()->format('mdH'), 'icon' => 'bi-broadcast', 'gate' => 'dashboard', 'url' => route('admin.fleet-map', ['type' => 'all-driver']) . '?zone_id=' . $zoneId,
                'text' => translate(key: '{n} customers in {place} wait for a driver at the same time. See who is online, and call drivers close by.', replace: ['n' => $trips->count(), 'place' => $trips->first()->zone?->name ?? '']), 'actions' => []];
        }
        // The same problem coming back: refunds of one store this week.
        $again = StoreRefund::with('brand')->where('source', StoreRefund::CUSTOMER)->where('created_at', '>=', now()->subDays(7))->get(['id', 'brand_id', 'reason'])->groupBy('brand_id')->filter(fn($g) => $g->count() >= 3)->take(2);
        foreach ($again as $brandId => $rows) {
            $why = $rows->groupBy('reason')->sortByDesc(fn($g) => $g->count())->keys()->first();
            $out[] = ['id' => 'refunds:' . $brandId . ':' . now()->format('oW'), 'icon' => 'bi-arrow-repeat', 'gate' => 'store', 'url' => route('admin.store-refund.index'),
                'text' => translate(key: '{n} customers of {store} asked for their money in 7 days. Most often: {why}.', replace: ['n' => $rows->count(), 'store' => $rows->first()->brand?->name ?? '',
                    'why' => mb_strtolower(translate(StoreRefund::REASONS[$why] ?? 'Something else'))]), 'actions' => []];
        }
        return $out;
    }
}
