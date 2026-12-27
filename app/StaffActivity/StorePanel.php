<?php

namespace App\StaffActivity;

use Illuminate\Support\Collection;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Entities\StoreItem;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\StoreManagement\Entities\StoreStaff;
use Modules\StoreManagement\Entities\StoreStatement;
use Modules\StoreManagement\Lib\StoreMoney;
use Modules\StoreManagement\Lib\StoreSettings;
use Modules\StoreManagement\Lib\StoreTeam;
use Modules\StoreManagement\Service\StoreOrderService;

/**
 * The activity button of a restaurant or shop: every order that waits for the kitchen, the refunds to
 * answer or send, what is owed, on every page of the portal. The owner sees each branch, a branch and
 * its staff their own kitchen; a line needs the same permission as the page it opens. Confirm, ready
 * and "leaves now" go through the board's own addresses, so the same rules hold.
 */
class StorePanel
{
    /** A new order waits this long before the board's own sound would have been missed. */
    private const LATE_AFTER_MINUTES = 5;

    public static function answer(object $who, Store $store, ?StoreStaff $staff, ?string $seen, bool $fresh): array
    {
        return Board::answer(self::scope($store), $store->id, $who, fn() => Board::gather([
            'orders' => fn() => self::orders($store),
            'refunds' => fn() => self::refunds($store),
            'money' => fn() => self::money($store),
            'menu' => fn() => self::menu($store),
        ]), fn(array $l) => self::may($l['gate'] ?? null, $staff), fn() => self::tips($store), $seen, $fresh, 4);
    }

    /** Owner, branches and staff of one brand see each other's "I'm on it". */
    public static function scope(Store $store): string
    {
        return 'store:' . $store->brand()->id;
    }

    /** The gate is the route a line opens ("owner": nobody else). */
    private static function may(?string $gate, ?StoreStaff $staff): bool
    {
        return !$staff || $gate === null || ($gate !== 'owner' && StoreTeam::allows($staff, $gate));
    }

    /** @return string[]|null the kitchens of this board */
    private static function kitchens(Store $store): array
    {
        return $store->isBranch() ? [$store->id] : $store->kitchens()->pluck('id')->all();
    }

    private static function orders(Store $store): array
    {
        $s = StoreSettings::all();
        $orders = StoreOrder::with(['items', 'store.parent', 'trip.driver'])->whereIn('store_id', self::kitchens($store))
            ->where(fn($q) => $q->whereIn('status', StoreOrder::ACTIVE)
                ->orWhere(fn($w) => $w->where('status', StoreOrder::AWAITING_PAYMENT)->whereNotNull('confirmed_at'))
                ->orWhere(fn($w) => $w->where('status', StoreOrder::DELIVERY_FAILED)->where('updated_at', '>=', now()->subDay())->whereHas('trip', fn($t) => $t->where('current_status', RETURNING))))
            ->orderBy('placed_at')->limit(60)->get();
        return $orders->map(fn(StoreOrder $o) => self::order($o, $s, $orders))->filter()->values()->all();
    }

    private static function order(StoreOrder $o, array $s, Collection $all): ?array
    {
        $many = $all->pluck('store_id')->unique()->count() > 1;
        $food = $o->items->map(fn($i) => $i->quantity . ' ' . $i->name)->implode(', ');
        $base = [
            'text' => implode(' · ', array_filter([$many ? $o->store?->branch_name : null, self::way($o), mb_strimwidth($food, 0, 110, '…')])),
            'money' => $o->items_subtotal, 'gate' => 'partner.orders', 'url' => route('partner.orders') . '#order-' . $o->id, 'icon' => 'bi-receipt',
        ];
        $line = fn(string $kind, string $group, string $title, array $more) => Line::make($kind, $o->id, $group, $more + ['title' => translate(key: $title, replace: ['ref' => $o->ref_id])] + $base);
        $call = Line::call(translate('Call the customer'), $o->receiver_phone);
        $driver = $o->trip?->driver_id && in_array($o->trip->current_status, [ACCEPTED, OUT_FOR_PICKUP, ONGOING, COMPLETED], true) ? $o->trip->driver : null;

        switch ($o->status) {
            case StoreOrder::AWAITING_CONFIRMATION:
            case StoreOrder::PLACED:
                $default = max(5, (int)($o->store?->default_prep_minutes ?: 20));
                $minutes = array_values(array_unique(array_merge([10, 15, 20, 30, 45, 60], [$default])));
                sort($minutes);
                return $line('order_new', Line::NOW, 'New order #{ref}', [
                    'icon' => 'bi-bell', 'since' => $o->placed_at, 'by' => $o->placed_at?->copy()->addMinutes($s['partner_response_minutes']), 'by_text' => translate('to answer'),
                    'ring' => Line::RING, 'weight' => 15,
                    'actions' => [Line::button($o->status === StoreOrder::PLACED ? translate('Accept') : translate('Confirm'), route('partner.orders.accept', $o->id), ['prep_minutes' => $default],
                        ['name' => 'prep_minutes', 'value' => $default, 'options' => array_map(fn($m) => ['v' => $m, 't' => $m . ' min'], $minutes)]), Line::link(translate('See or change'), $base['url'])],
                ]);
            case StoreOrder::CHANGES_PROPOSED:
                return $line('order_changes', Line::PROGRESS, 'Order #{ref}: the customer looks at your changes', ['icon' => 'bi-hourglass-split', 'since' => $o->proposed_at,
                    'by' => $o->proposed_at?->copy()->addMinutes(StoreOrderService::ANSWER_MINUTES), 'by_text' => translate('to answer'), 'weight' => 4]);
            case StoreOrder::AWAITING_PAYMENT:
                return $line('order_pay', Line::PROGRESS, 'Order #{ref}: the customer pays', ['icon' => 'bi-phone', 'since' => $o->confirmed_at, 'by' => $o->pay_by, 'by_text' => translate('to pay'), 'weight' => 4]);
            case StoreOrder::ACCEPTED:
                return self::cooking($o, $line);
            case StoreOrder::RIDER_REQUESTED:
                if ($driver) {
                    return $line('order_rider', Line::PROGRESS, 'Order #{ref}: a rider comes for it', ['icon' => 'bi-bicycle', 'since' => $o->rider_requested_at, 'weight' => 5,
                        'text' => implode(' · ', array_filter([Line::name($driver), $base['text']])), 'actions' => [Line::call(translate('Call the rider'), $driver->phone)]]);
                }
                $tried = $o->rider_attempts >= 3;
                $held = $o->trip && $o->trip->current_status === PENDING && \Modules\TripManagement\Lib\TripReservation::active($o->trip);
                return $line('order_rider_wait', $tried ? Line::NOW : Line::PROGRESS, $tried ? 'No rider yet for order #{ref}' : 'Order #{ref}: looking for a rider', [
                    'icon' => 'bi-bicycle', 'since' => $o->rider_requested_at, 'weight' => $tried ? 9 : 5, 'ring' => $tried ? Line::CHIME : 0,
                    'actions' => [$held ? Line::button(translate('Ring every rider'), route('partner.orders.open-riders', $o->id)) : null, $tried ? $call : null],
                ]);
            case StoreOrder::PICKED_UP:
                return $line('order_away', Line::PROGRESS, $o->byStore() ? 'Order #{ref}: your staff is on the way' : 'Order #{ref}: on the way to the customer', ['icon' => 'bi-geo-alt', 'since' => $o->picked_up_at, 'weight' => 3,
                    'actions' => $o->byStore() ? [Line::link(translate('Type the customer\'s code'), $base['url'])] : []]);
            case StoreOrder::DELIVERY_FAILED:
                return $line('order_back', Line::PROGRESS, 'Order #{ref} comes back: give the rider the code on your board', ['icon' => 'bi-arrow-return-left', 'since' => $o->updated_at, 'weight' => 7]);
        }
        return null;
    }

    /** Paid and in the kitchen. */
    private static function cooking(StoreOrder $o, callable $line): array
    {
        $here = !$o->isDelivery();
        if ($here && $o->ready_told_at) {
            return $line('order_wait_customer', Line::PROGRESS, 'Order #{ref} is ready: the customer gives the code', ['icon' => 'bi-check2-circle', 'since' => $o->ready_told_at, 'weight' => 4,
                'actions' => [Line::link(translate('Type the customer\'s code'), route('partner.orders') . '#order-' . $o->id)]]);
        }
        $late = $o->ready_at && $o->ready_at->isPast();
        $ready = Line::button(translate('It is ready'), route('partner.orders.ready', $o->id));
        if ($o->byStore()) {
            $ready = Line::button(translate('Leaves now'), route('partner.orders.out', $o->id));
        }
        return $line('order_cooking', $late ? Line::NOW : Line::PROGRESS, $late ? 'Order #{ref} should be ready' : 'Order #{ref} in the kitchen', [
            'icon' => 'bi-fire', 'since' => $o->paid_at ?? $o->accepted_at, 'by' => $o->ready_at, 'by_text' => translate('to be ready'), 'weight' => $late ? 10 : 6,
            // One sound when the time is over, not when an order was ready early.
            'ring' => $late && $o->ready_at->gt(now()->subMinutes(self::LATE_AFTER_MINUTES)) ? Line::CHIME : 0,
            'actions' => [$ready],
        ]);
    }

    private static function way(StoreOrder $o): ?string
    {
        return match ($o->fulfilment) {
            StoreOrder::DINE_IN => translate('Eats there') . ($o->arrive_at ? ' ' . $o->arrive_at->format('H:i') : ''),
            StoreOrder::PICKUP => translate('Collects it') . ($o->arrive_at ? ' ' . $o->arrive_at->format('H:i') : ''),
            StoreOrder::ROOM => translate('Room service') . ($o->room_label ? ' ' . $o->room_label : ''),
            default => $o->byStore() ? translate('Your staff bring it') : null,
        };
    }

    private static function refunds(Store $store): array
    {
        return StoreRefund::forStore($store->brand()->id, $store->isBranch() ? [$store->id] : null)->with(['order:id,ref_id', 'store'])->orderBy('updated_at')->limit(20)->get()
            ->map(function (StoreRefund $r) {
                $asked = $r->status === StoreRefund::ASKED;
                return Line::make($asked ? 'refund_answer' : 'refund_send', $r->id, Line::NOW, [
                    'title' => translate(key: $asked ? 'Order #{ref}: answer the refund' : 'Order #{ref}: send the money back', replace: ['ref' => $r->order?->ref_id]),
                    'text' => implode(' · ', array_filter([$r->store?->branch_name, $r->reason ? translate(StoreRefund::REASONS[$r->reason] ?? $r->reason) : null, $asked ? translate('Not answered in time, E-Ride decides') : translate('By Mobile Money, then type the reference')])),
                    'icon' => 'bi-arrow-counterclockwise', 'since' => $r->updated_at, 'by' => $asked ? $r->answer_by : $r->send_by, 'by_text' => $asked ? translate('to answer') : translate('to send'),
                    'money' => $asked ? $r->asked_amount : $r->amount, 'ring' => Line::CHIME, 'weight' => 8, 'gate' => 'partner.refunds', 'url' => route('partner.refunds'),
                ]);
            })->all();
    }

    /** What the business owes E-Ride: the owner's. */
    private static function money(Store $store): array
    {
        if ($store->isBranch()) {
            return [];
        }
        $out = StoreStatement::where('store_id', $store->id)->where('status', StoreStatement::DUE)->orderBy('due_at')->limit(5)->get()->map(fn(StoreStatement $st) => Line::make('statement', $st->id, $st->isLate() ? Line::NOW : Line::LATER, [
            'title' => $st->isLate() ? translate('Your E-Ride statement is late') : translate('An E-Ride statement to pay'),
            'text' => $st->period_from->format('d/m') . ' - ' . $st->period_to->format('d/m'), 'icon' => 'bi-receipt', 'by' => $st->due_at, 'by_text' => translate('to pay'), 'money' => $st->amount,
            'weight' => $st->isLate() ? 7 : 3, 'gate' => 'owner', 'url' => route('partner.payments') . '#owed',
        ]))->all();
        if ($store->limit_reached_at) {
            $out[] = Line::make('limit', $store->id, Line::NOW, ['title' => translate('You owe E-Ride more than your limit'), 'icon' => 'bi-exclamation-octagon', 'since' => $store->limit_reached_at ? \Illuminate\Support\Carbon::parse($store->limit_reached_at) : null,
                'money' => StoreMoney::owed($store)['total'], 'weight' => 7, 'gate' => 'owner', 'url' => route('partner.payments') . '#owed']);
        }
        if (StoreMoney::refusal($store) === 'own_fapshi') {
            $out[] = Line::make('own_fapshi', $store->id, Line::NOW, ['title' => translate('Connect your own Fapshi to take orders in the app.'), 'icon' => 'bi-phone-vibrate', 'weight' => 7, 'gate' => 'owner', 'url' => route('partner.payments')]);
        }
        return $out;
    }

    /** Small things that bring orders, for a quiet moment. */
    private static function menu(Store $store): array
    {
        $brand = $store->brand();
        $bare = StoreItem::where('store_id', $brand->id)->where('is_available', 1)->where(fn($q) => $q->whereNull('image')->orWhere('image', ''))->count();
        return !$bare ? [] : [Line::make('no_photo', $brand->id, Line::LATER, ['title' => translate(key: $bare === 1 ? 'One item has no photo' : '{n} items have no photo', replace: ['n' => $bare]),
            'text' => translate('Customers choose with their eyes: a clear photo sells more.'), 'icon' => 'bi-camera', 'weight' => 1, 'gate' => 'partner.menu', 'url' => route('partner.menu')])];
    }

    // ------------------------------------------------------------ what E-Ride noticed

    private static function tips(Store $store): array
    {
        $out = [];
        $ids = self::kitchens($store);
        $kitchens = $store->isBranch() ? collect([$store]) : $store->kitchens();
        $today = StoreOrder::with('items')->whereIn('store_id', $ids)->where('placed_at', '>=', today())->get();
        $label = fn($id) => $kitchens->count() > 1 ? ' (' . ($kitchens->firstWhere('id', $id)?->branch_name ?: $kitchens->firstWhere('id', $id)?->name) . ')' : '';

        // The same item missing again and again: sold out, but still on the menu.
        $soldOut = [translate(key: 'An item is sold out', locale: 'en'), translate(key: 'An item is sold out', locale: 'fr')];
        $missing = [];
        foreach ($today as $o) {
            $gone = collect($o->proposal['lines'] ?? [])->filter(fn($l) => in_array($l['change'] ?? '', ['removed', 'swapped'], true))->map(fn($l) => $l['was_name'] ?? null);
            if ($o->status === StoreOrder::REJECTED && in_array($o->cancel_reason, $soldOut, true)) {
                $gone = $gone->concat($o->items->pluck('name'));
            }
            foreach ($gone->filter()->unique() as $name) {
                $missing[$o->store_id][$name] = ($missing[$o->store_id][$name] ?? 0) + 1;
            }
        }
        foreach ($missing as $kitchenId => $names) {
            arsort($names);
            foreach (array_slice(array_filter($names, fn($n) => $n >= 2), 0, 2, true) as $name => $n) {
                $item = StoreItem::where('store_id', $store->brand()->id)->where('name', $name)->first();
                $kitchen = $kitchens->firstWhere('id', $kitchenId);
                if (!$item || !$kitchen || $item->menuState(now(), $kitchen->stateMap()->get($item->id)) !== StoreItem::AVAILABLE) {
                    continue;
                }
                $out[] = ['id' => 'soldout:' . $item->id . ':' . $kitchenId . ':' . today()->format('md'), 'icon' => 'bi-basket', 'gate' => 'partner.menu.item.availability', 'url' => null,
                    'text' => translate(key: '{item} was missing in {n} orders today{branch}, and customers can still order it.', replace: ['item' => $name, 'n' => $n, 'branch' => $label($kitchenId)]),
                    'actions' => [Line::button(translate('Mark it sold out today'), route('partner.menu.item.availability', $item->id), ['state' => StoreItem::SOLD_OUT, 'kitchen' => $kitchenId])]];
            }
        }

        // Orders lost because nobody answered.
        $lost = $today->where('cancelled_by', 'timeout');
        if ($lost->count() >= 2) {
            $out[] = ['id' => 'lost:' . $store->id . ':' . today()->format('md') . ':' . $lost->count(), 'icon' => 'bi-telephone-x', 'gate' => 'partner.orders', 'url' => route('partner.orders.history'),
                'text' => translate(key: 'Nobody answered {n} orders today, worth {sum}. Keep this page open with the sound on.', replace: ['n' => $lost->count(), 'sum' => getCurrencyFormat($lost->sum('items_subtotal'))]), 'actions' => []];
        }

        // Switched off, but the hours say open.
        if (!$store->is_open && $store->is_active && ($hours = $store->hoursFor(now())) && now()->format('H:i') >= $hours[0] && now()->format('H:i') <= $hours[1]) {
            $out[] = ['id' => 'closed:' . $store->id . ':' . now()->format('mdH'), 'icon' => 'bi-door-closed', 'gate' => 'partner.store.open', 'url' => null,
                'text' => $hours === ['00:00', '23:59'] ? translate('You are switched to closed, so nobody can order.')
                    : translate(key: 'You are switched to closed, but your hours say open until {time}.', replace: ['time' => $hours[1]]),
                'actions' => [Line::button(translate('Open now'), route('partner.store.open'), ['is_open' => 1])]];
        }

        // Orders that are ready later than said, again and again.
        $slow = StoreOrder::whereIn('store_id', $ids)->where('status', StoreOrder::DELIVERED)->where('delivered_at', '>=', now()->subDays(7))->whereNotNull('prep_minutes')->whereNull('arrive_at')
            ->latest('delivered_at')->limit(40)->get(['id', 'paid_at', 'accepted_at', 'ready_at', 'prep_minutes'])
            ->map(fn($o) => $o->ready_at && ($o->paid_at ?? $o->accepted_at) ? ($o->paid_at ?? $o->accepted_at)->diffInMinutes($o->ready_at, false) - $o->prep_minutes : null)->filter(fn($m) => $m !== null && $m < 180);
        if ($slow->count() >= 5 && $slow->avg() >= 6) {
            $out[] = ['id' => 'slow:' . $store->id . ':' . now()->format('oW'), 'icon' => 'bi-stopwatch', 'gate' => 'partner.store', 'url' => route('partner.store'),
                'text' => translate(key: 'Your last {n} orders were ready about {m} minutes later than you said. Say a longer time: customers mind waiting less when they know.', replace: ['n' => $slow->count(), 'm' => (int)round($slow->avg())]), 'actions' => []];
        }
        return $out;
    }
}
