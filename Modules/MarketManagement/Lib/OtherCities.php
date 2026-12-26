<?php

namespace Modules\MarketManagement\Lib;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Entities\MarketShopSend;
use Modules\ZoneManagement\Lib\Cities;

/**
 * Buying from another city: who may sell there, which cities a shop sends to, at what price, and
 * what a buyer in one city can do with an item in another (have it sent, collect it there, get it
 * online, ask). One place decides it, for the app, the shop websites and the orders.
 */
class OtherCities
{
    public const MAX_ROWS = 60;

    /** May this shop send to other cities? Null: yes; else why not, in words. */
    public static function whyNot(MarketShop $shop, ?array $settings = null): ?string
    {
        $settings ??= MarketSettings::all();
        return match (true) {
            !$settings['far_enabled'] => translate('Selling to other cities is off right now.'),
            !$shop->isLive() => translate('This shop is closed.'),
            $settings['far_who'] === 'verified' && !$shop->isVerified() => translate('Only E-Ride Verified shops can sell to other cities. Ask E-Ride to verify your shop first.'),
            default => null,
        };
    }

    public static function active(MarketShop $shop, ?array $settings = null): bool
    {
        return $shop->sends_far && self::whyNot($shop, $settings) === null;
    }

    /** How this shop sends to a city: the row for that city (or the city it is served with), else "all other cities". */
    public static function to(MarketShop $shop, ?array $city): ?MarketShopSend
    {
        if (!$city || !self::active($shop) || self::sameCity($shop, $city)) {
            return null;
        }
        $rows = $shop->sends;
        return $rows->firstWhere('city_id', $city['id'])
            ?? $rows->first(fn($r) => $r->city_id !== null && (Cities::get($r->city_id)['area_id'] ?? null) === $city['area_id'])
            ?? $rows->first(fn($r) => $r->city_id === null);
    }

    /** A shop whose city is not known counts as here: nothing false is said about it. */
    public static function sameCity(MarketShop $shop, ?array $city): bool
    {
        $its = Cities::get($shop->city_id);
        return !$its || !$city || $its['area_id'] === $city['area_id'];
    }

    /**
     * What a person in $home can do with this shop's item:
     * way: here | sends | online | pickup | ask, the shop's city, and the sending when it sends.
     */
    public static function reach(MarketShop $shop, ?array $home, ?MarketItem $item = null): array
    {
        $city = Cities::get($shop->city_id);
        $base = ['city' => Cities::label($city), 'city_id' => $city['id'] ?? null, 'other_city' => false, 'to' => Cities::label($home), 'way' => 'here', 'send' => null];
        if (self::sameCity($shop, $home)) {
            return $base;
        }
        $base['other_city'] = true;
        if ($item && ($item->isDigital() || ($item->isService() && in_array('online', $item->whereList(), true)))) {
            return ['way' => 'online'] + $base;
        }
        if ($item?->isService()) {
            return ['way' => 'pickup'] + $base;
        }
        $send = $item && (!$item->far || $item->isZamaCopy()) ? null : self::to($shop, $home);
        if ($send) {
            return ['way' => 'sends', 'send' => self::present($send)] + $base;
        }
        return ['way' => in_array('pickup', $shop->fulfilmentList(), true) && (!$item || $item->pickup) ? 'pickup' : 'ask'] + $base;
    }

    public static function present(MarketShopSend $s): array
    {
        return [
            'city_id' => $s->city_id,
            'city' => Cities::label(Cities::get($s->city_id)),
            'way' => $s->way,
            'agency' => $s->agency,
            'price' => $s->price,
            'collect' => $s->collect,
            'days' => $s->days,
        ];
    }

    /** When a buyer in another city pays: before it is sent, or once they have the parcel. */
    public static function payMethods(MarketShop $shop, ?array $settings = null): array
    {
        $settings ??= MarketSettings::all();
        $list = match ($shop->far_pay) {
            'before' => ['before'],
            'arrival' => ['momo_delivery'],
            default => ['before', 'momo_delivery'],
        };
        if ($settings['before_pay_verified_only'] && !$shop->isVerified()) {
            $list = array_values(array_diff($list, ['before']));
        }
        return $list ?: ['momo_delivery'];
    }

    /** The shops that send to this city: their items come first among those of other cities. @return string[] */
    public static function shopIdsTo(?array $home): array
    {
        $settings = MarketSettings::all();
        if (!$home || !$settings['far_enabled']) {
            return [];
        }
        $area = Cities::together($home);
        return MarketShop::query()->where('status', MarketShop::LIVE)->where('sends_far', true)
            ->when($settings['far_who'] === 'verified', fn($q) => $q->whereNotNull('verified_at'))
            ->whereHas('sends', fn($s) => $s->whereNull('city_id')->orWhereIn('city_id', $area))
            ->pluck('id')->all();
    }

    /** The shop's own view: its switch, its cities, and why it cannot (yet). */
    public static function settingsOf(MarketShop $shop): array
    {
        return [
            'on' => (bool)$shop->sends_far,
            'active' => self::active($shop) && $shop->sends->isNotEmpty(),
            'why_not' => self::whyNot($shop),
            'pay' => $shop->far_pay ?: 'both',
            'cities' => $shop->sends->map(fn($s) => self::present($s))->values()->all(),
            'max_days' => MarketSettings::all()['far_max_days'],
        ];
    }

    /** One line for a web page: "Sends to other cities: Douala, 2,000 FCFA, about 2 days". Null: it does not. $t: the page's words. */
    public static function line(MarketShop $shop, array $t, ?MarketItem $item = null, int $show = 4): ?string
    {
        if ($item && (!$item->far || $item->isDigital() || $item->isService())) {
            return null;
        }
        $list = self::publicList($shop);
        if (!$list) {
            return null;
        }
        $parts = array_map(fn($s) => str_replace([':city', ':price', ':days'], [
            $s['city'] ?? $t['send_all'],
            $s['price'] > 0 ? ($s['collect'] ? str_replace(':price', getCurrencyFormat($s['price']), $t['send_at_agency']) : getCurrencyFormat($s['price'])) : $t['send_free'],
            $s['days'] === 1 ? $t['one_day'] : str_replace(':n', (string)$s['days'], $t['n_days']),
        ], $t['send_line']), array_slice($list, 0, $show));
        $more = count($list) - $show;
        return str_replace(':list', implode('; ', $parts) . ($more > 0 ? '; ' . str_replace(':n', (string)$more, $t['send_more']) : ''), $t['sends_to']);
    }

    /** What buyers read on the shop: where it sends, cheapest first. */
    public static function publicList(MarketShop $shop): array
    {
        return self::active($shop) ? $shop->sends->sortBy('price')->map(fn($s) => self::present($s))->values()->all() : [];
    }

    /**
     * The seller's choice, saved whole: on or off, when buyers pay, and the cities.
     * @param array{on?:bool, pay?:?string, cities?:array} $data
     */
    public static function save(MarketShop $shop, array $data): MarketShop
    {
        $settings = MarketSettings::all();
        $on = (bool)($data['on'] ?? false);
        if ($on && ($why = self::whyNot($shop, $settings))) {
            throw ValidationException::withMessages(['sending' => $why]);
        }
        $rows = [];
        foreach (array_slice((array)($data['cities'] ?? []), 0, self::MAX_ROWS) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $cityId = trim((string)($row['city_id'] ?? '')) === '' ? null : (int)$row['city_id'];
            $city = Cities::get($cityId);
            if ($cityId !== null && !$city) {
                throw ValidationException::withMessages(['cities' => translate('Choose the city from the list.')]);
            }
            if ($city && Cities::get($shop->city_id) && self::sameCity($shop, $city)) {
                throw ValidationException::withMessages(['cities' => translate(key: 'Your shop is in {city}: this is for other cities.', replace: ['city' => Cities::label($city)])]);
            }
            $price = $row['price'] ?? 0;
            if ($price !== null && $price !== '' && (!is_numeric($price) || (float)$price < 0 || (float)$price > 1000000)) {
                throw ValidationException::withMessages(['price' => translate('Give the price of sending as a number, or 0 when it is free.')]);
            }
            $way = in_array($row['way'] ?? null, MarketShopSend::WAYS, true) ? $row['way'] : 'bus';
            $agency = trim(preg_replace('/\s+/u', ' ', (string)($row['agency'] ?? '')));
            $rows[$cityId ?? 'all'] = [
                'city_id' => $cityId,
                'way' => $way,
                'agency' => $agency === '' || $way === 'own' ? null : mb_substr($agency, 0, 80),
                'price' => round((float)$price, 2),
                // Only an agency or a courier takes money at its counter.
                'collect' => $way !== 'own' && filter_var($row['collect'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'days' => max(1, min($settings['far_max_days'], (int)($row['days'] ?? 2))),
            ];
        }
        if ($on && $rows === []) {
            throw ValidationException::withMessages(['cities' => translate('Add at least one city you send to.')]);
        }
        DB::transaction(function () use ($shop, $on, $data, $rows) {
            MarketShopSend::where('shop_id', $shop->id)->delete();
            foreach ($rows as $row) {
                MarketShopSend::create(['shop_id' => $shop->id] + $row);
            }
            $shop->update(['sends_far' => $on, 'far_pay' => in_array($data['pay'] ?? null, ['before', 'arrival', 'both'], true) ? $data['pay'] : ($shop->far_pay ?: 'both')]);
        });
        return $shop->fresh();
    }

    /**
     * The cities of the picker: every main city, how many things are for sale there and how many of
     * those are sent to $home. The person's own first, then those with something.
     */
    public static function picker(?array $home, ?string $viewer = null): array
    {
        $counts = MarketItem::query()->whereIn('market_items.status', MarketItem::PUBLIC)->listed()
            ->join('market_shops as s', 's.id', '=', 'market_items.shop_id')->where('s.status', MarketShop::LIVE)->whereNull('market_items.deleted_at')
            ->where(fn($w) => $w->where('market_items.sale_type', '!=', 'auction')
                ->orWhereHas('auction', fn($a) => $a->where('status', 'live')->where('ends_at', '>', now())))
            ->selectRaw('s.city_id, COUNT(*) as n')->groupBy('s.city_id')->pluck('n', 's.city_id');
        return self::byCity($counts, $home, true);
    }

    /** Numbers by city id, added up per main city. $all: the cities with nothing too. */
    public static function byCity(Collection $counts, ?array $home, bool $all = false): array
    {
        $sum = [];
        foreach ($counts as $id => $n) {
            if ($area = Cities::area(Cities::get($id))) {
                $sum[$area['id']] = ($sum[$area['id']] ?? 0) + (int)$n;
            }
        }
        $mine = $home['area_id'] ?? null;
        return collect(Cities::all())->filter(fn($c) => $c['area_id'] === $c['id'] && ($all || isset($sum[$c['id']])))
            ->map(fn($c) => ['id' => $c['id'], 'name' => Cities::label($c), 'items' => $sum[$c['id']] ?? 0, 'mine' => $c['id'] === $mine])
            ->sort(fn($a, $b) => [$b['mine'], $b['items'], $a['name']] <=> [$a['mine'], $a['items'], $b['name']])->values()->all();
    }
}
