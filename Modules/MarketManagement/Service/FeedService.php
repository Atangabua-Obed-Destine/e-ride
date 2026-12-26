<?php

namespace Modules\MarketManagement\Service;

use App\Lib\SmartSearch;
use Illuminate\Support\Collection;
use Modules\MarketManagement\Entities\MarketBlock;
use Modules\MarketManagement\Entities\MarketFollow;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\OtherCities;
use Modules\ZoneManagement\Lib\CityScope;

/** Browsing: newest public items, by category, search, followed shops, nearest first. Blocked shops never show. */
class FeedService
{
    /**
     * where: the city looked at (CityScope: only it, or it first); elsewhere: only the other cities;
     * home: the buyer's own city, so what can be sent there comes first among other cities;
     * sends: only what can be sent there.
     * @param array{category?:string, q?:string, following?:bool, lat?:float, lng?:float, shop?:string, where?:CityScope, elsewhere?:bool, home?:?array, sends?:bool} $filters
     * @return array{total:int, items:Collection, elsewhere:?int, cities:Collection}
     */
    public function items(?string $viewer, array $filters, int $offset, int $limit): array
    {
        $query = MarketItem::with(['photos', 'shop.sends', 'auction'])
            ->whereIn('market_items.status', MarketItem::PUBLIC)
            ->whereHas('shop', fn($s) => $s->where('status', MarketShop::LIVE));
        if ($viewer) {
            $blocked = MarketBlock::where('user_id', $viewer)->pluck('shop_id');
            if ($blocked->isNotEmpty()) {
                $query->whereNotIn('market_items.shop_id', $blocked);
            }
            if (!empty($filters['following'])) {
                $query->whereIn('market_items.shop_id', MarketFollow::where('user_id', $viewer)->pluck('shop_id'));
            }
        }
        if (!empty($filters['category'])) {
            $query->where('market_items.category', $filters['category']);
        }
        // Retail: everything; wholesale: items with a wholesale price.
        if (($filters['kind'] ?? null) === 'wholesale') {
            $query->whereNotNull('market_items.wholesale_price')->whereNotNull('market_items.wholesale_min');
        }
        // Auctions show while they run (an ended auction is reached by its link only).
        $query->where(fn($w) => $w->where('market_items.sale_type', '!=', 'auction')
            ->orWhereHas('auction', fn($a) => $a->where('status', 'live')->where('ends_at', '>', now())));
        // Services: one kind (hair and beauty, repairs...), or only those who come to the client.
        if (!empty($filters['service_kind'])) {
            $query->where('market_items.condition', 'service')->where('market_items.service_kind', $filters['service_kind']);
        }
        if (($filters['comes'] ?? null) === '1') {
            $query->where('market_items.condition', 'service')->whereJsonContains('market_items.service_where', 'client');
        }
        if (($filters['sale'] ?? null) === 'auction') {
            $query->where('market_items.sale_type', 'auction');
        }
        if (in_array($filters['seller'] ?? null, ['private', 'shop'], true)) {
            $query->whereHas('shop', fn($s) => $s->where('kind', $filters['seller']));
        }
        if (!empty($filters['verified'])) {
            $query->whereHas('shop', fn($s) => $s->whereNotNull('verified_at'));
        }
        if (!empty($filters['shop'])) {
            // A shop's own page also shows what it resells (zama copies).
            $query->whereHas('shop', fn($s) => $s->where('slug', $filters['shop']))->where('market_items.zama_only', false);
        } else {
            // Everywhere else: no zama copies (the same thing ten times at ten prices), no "resellers only".
            $query->listed();
        }
        // Search: any word order, English, French or Pidgin, plurals, one typo forgiven (SmartSearch).
        $search = null;
        if (($q = trim((string)($filters['q'] ?? ''))) !== '') {
            $search = self::search($q);
            $search->constrain($query, ['market_items.title', 'market_items.description', 'market_items.tags_search'], ['shop' => ['name']]);
        }
        /** @var CityScope|null $where */
        $where = $filters['where'] ?? null;
        $ids = $where?->ids() ?? [];
        $only = (bool)$where?->only;
        $others = !empty($filters['elsewhere']) && $ids !== [];
        $elsewhere = null;
        $cities = collect();
        $senders = $where && !$only ? OtherCities::shopIdsTo($filters['home'] ?? $where->city) : [];
        if (!empty($filters['sends'])) {
            $query->whereIn('market_items.shop_id', $senders ?: ['none'])->where('market_items.far', true)->whereNotIn('market_items.condition', ['service', 'digital']);
        }
        // A search is split by city after ranking, so the numbers are what the lists will show.
        if (!$search && $only) {
            // Not known where a shop is: with the other cities, never lost.
            $cities = (clone $query)->join('market_shops as cs', 'cs.id', '=', 'market_items.shop_id')
                ->where(fn($w) => $w->whereNotIn('cs.city_id', $ids)->orWhereNull('cs.city_id'))
                ->toBase()->select([])->selectRaw('cs.city_id, COUNT(*) as n')->groupBy('cs.city_id')->pluck('n', 'cs.city_id');
            $elsewhere = (int)$cities->sum();
            $query->whereHas('shop', fn($s) => $s->whereIn('city_id', $ids));
        } elseif (!$search && $others) {
            $query->whereHas('shop', fn($s) => $s->where(fn($w) => $w->whereNotIn('city_id', $ids)->orWhereNull('city_id')));
        }
        $total = $search ? 0 : (clone $query)->count();
        // Shops that let orders expire again and again go after the others for a week.
        $query->join('market_shops as rank_shop', 'rank_shop.id', '=', 'market_items.shop_id')
            ->select('market_items.*')
            ->orderByRaw('CASE WHEN rank_shop.demoted_until IS NOT NULL AND rank_shop.demoted_until > ? THEN 1 ELSE 0 END', [now()]);
        if ($where && $ids && (!$only || $search)) {
            // The person's own city first, the others after.
            $query->orderByRaw('CASE WHEN rank_shop.city_id IN (' . implode(',', array_map('intval', $ids)) . ') THEN 0 WHEN rank_shop.city_id IS NULL THEN 1 ELSE 2 END');
        }
        if ($senders) {
            // Then what can be sent to the person's city, before what they would have to go and get.
            $query->orderByRaw('CASE WHEN market_items.far = 1 AND market_items.shop_id IN (' . implode(',', array_fill(0, count($senders), '?')) . ') THEN 0 ELSE 1 END', $senders);
        }
        if (isset($filters['lat'], $filters['lng'])) {
            // Nearest shops first (their pickup point), then newest.
            $query->join('market_shops as near', 'near.id', '=', 'market_items.shop_id')
                ->select('market_items.*')
                ->orderByRaw('CASE WHEN near.pickup_lat IS NULL THEN 1 ELSE 0 END')
                ->orderByRaw('POW(near.pickup_lat - ?, 2) + POW((near.pickup_lng - ?) * COS(RADIANS(?)), 2)',
                    [(float)$filters['lat'], (float)$filters['lng'], (float)$filters['lat']]);
        }
        $query->orderByDesc('market_items.created_at');
        if ($search) {
            // The best matches first; nearest and newest among equals (the order above).
            $ranked = self::ranked($search, $query->take(SmartSearch::CANDIDATES)->get());
            if ($ids) {
                $here = fn(MarketItem $i) => in_array((int)$i->shop?->city_id, $ids, true);
                if ($only) {
                    [$ranked, $rest] = $ranked->partition($here);
                    $elsewhere = $rest->count();
                    $cities = $rest->countBy(fn(MarketItem $i) => (int)$i->shop?->city_id);
                } else {
                    if ($others) {
                        $ranked = $ranked->reject($here);
                    }
                    // Among what matches, the own city still comes first, then what can be sent there
                    // (a stable sort keeps the order within each).
                    $ranked = $ranked->sortBy(fn(MarketItem $i) => $here($i) ? 0 : ($i->far && in_array($i->shop_id, $senders, true) ? 1 : 2));
                }
                $ranked = $ranked->values();
            }
            return ['total' => $ranked->count(), 'items' => $ranked->slice($offset, $limit)->values(), 'elsewhere' => $elsewhere, 'cities' => $cities];
        }
        $items = $query->skip($offset)->take($limit)->get();
        return ['total' => $total, 'items' => $items, 'elsewhere' => $elsewhere, 'cities' => $cities];
    }

    /** A Market search, with the words of live posts to forgive typos. */
    public static function search(string $q): SmartSearch
    {
        return SmartSearch::parse($q, 'market', fn() => MarketItem::whereIn('status', MarketItem::PUBLIC)
            ->get(['title', 'tags'])->flatMap(fn($i) => array_merge([$i->title], (array)$i->tags))
            ->merge(MarketShop::where('status', MarketShop::LIVE)->pluck('name')));
    }

    /**
     * Items matching the search by what they are, best first. A shop's name brings its items
     * only when the search is that name as typed ("mbah fabrics"), and then they come first:
     * one word of it ("shoes" in "Mbah's Fabrics & Shoes") must not bring the shop's fabric.
     */
    public static function ranked(SmartSearch $search, Collection $candidates): Collection
    {
        $words = $search->words();
        $shopHits = $candidates->filter(function (MarketItem $i) use ($search, $words) {
            $name = (string)$i->shop?->name;
            $m = $search->match([$name => 3], true);
            if ($m['found'] !== $m['of']) {
                return false;
            }
            // One word is the shop only if it is how the name starts ("mbah", not "shoes").
            return count($words) > 1 || str_starts_with(SmartSearch::stem(SmartSearch::tokens($name)[0] ?? ''), $words[0]);
        });
        $own = $search->rank($candidates, fn(MarketItem $i) => self::fields($i));
        return $shopHits->concat($own->reject(fn(MarketItem $i) => $shopHits->contains('id', $i->id)))->values();
    }

    /** What a search looks at in an item, and how much each counts. */
    public static function fields(MarketItem $i): array
    {
        return [
            (string)$i->title => 3,
            implode(' ', (array)$i->tags) => 2,
            (string)$i->description => 1,
        ];
    }

    /** The followed shops for the strip on the Market screen. */
    public function followedShops(string $viewer, int $limit = 20): Collection
    {
        return MarketShop::where('status', MarketShop::LIVE)
            ->whereIn('id', MarketFollow::where('user_id', $viewer)->pluck('shop_id'))
            ->latest('updated_at')->limit($limit)->get();
    }
}
