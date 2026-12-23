<?php

namespace Modules\MarketManagement\Service;

use App\Lib\SmartSearch;
use Illuminate\Support\Collection;
use Modules\MarketManagement\Entities\MarketBlock;
use Modules\MarketManagement\Entities\MarketFollow;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\ZoneManagement\Lib\CityScope;

/** Browsing: newest public items, by category, search, followed shops, nearest first. Blocked shops never show. */
class FeedService
{
    /**
     * @param array{category?:string, q?:string, following?:bool, lat?:float, lng?:float, shop?:string} $filters
     * @return array{total:int, items:Collection}
     */
    public function items(?string $viewer, array $filters, int $offset, int $limit): array
    {
        $query = MarketItem::with(['photos', 'shop', 'auction'])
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
        $elsewhere = null;
        if ($where?->only) {
            $elsewhere = (clone $query)->whereHas('shop', fn($s) => $s->whereNotIn('city_id', $where->ids())->orWhereNull('city_id'))->count();
            $query->whereHas('shop', fn($s) => $s->whereIn('city_id', $where->ids()));
        }
        $total = $search ? 0 : (clone $query)->count();
        // Shops that let orders expire again and again go after the others for a week.
        $query->join('market_shops as rank_shop', 'rank_shop.id', '=', 'market_items.shop_id')
            ->select('market_items.*')
            ->orderByRaw('CASE WHEN rank_shop.demoted_until IS NOT NULL AND rank_shop.demoted_until > ? THEN 1 ELSE 0 END', [now()]);
        if ($where && !$where->only) {
            // The person's own city first, the others after.
            $where->apply($query, 'rank_shop.city_id');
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
            if ($where && !$where->only && $where->ids()) {
                // Among what matches, the own city still comes first (a stable sort keeps the order within each).
                $ids = $where->ids();
                $ranked = $ranked->sortBy(fn(MarketItem $i) => in_array((int)$i->shop?->city_id, $ids, true) ? 0 : 1)->values();
            }
            return ['total' => $ranked->count(), 'items' => $ranked->slice($offset, $limit)->values(), 'elsewhere' => $elsewhere];
        }
        $items = $query->skip($offset)->take($limit)->get();
        return ['total' => $total, 'items' => $items, 'elsewhere' => $elsewhere];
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
