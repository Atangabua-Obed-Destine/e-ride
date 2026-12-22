<?php

namespace Modules\MarketManagement\Http\Controllers\Web\Site;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Lib\MarketLinks;
use Modules\MarketManagement\Lib\MarketSettings;
use Modules\MarketManagement\Lib\MarketSite;
use Modules\MarketManagement\Service\FeedService;
use Modules\MarketManagement\Service\ShopService;

/** A shop's website: its catalogue (search, categories, order), each item, and the shop's page. */
class SitePageController extends SiteBase
{
    public const PER_PAGE = 48;

    public function __construct(protected ShopService $shops)
    {
    }

    public function home(Request $request): Response
    {
        $shop = $this->shop($request);
        $this->shops->visit($shop, $request->ip() . '|' . $request->userAgent());
        $all = $this->items($shop);
        $total = $all->count();
        $categories = $all->whereNotNull('category')->countBy('category')->sortDesc()->all();
        $categories = array_intersect_key($categories, array_flip(MarketSettings::CATEGORIES));

        $q = trim(mb_substr((string)$request->query('q', ''), 0, 80));
        $cat = isset($categories[$request->query('cat')]) ? (string)$request->query('cat') : null;
        $inStock = $request->boolean('stock');
        $sort = in_array($request->query('sort'), ['low', 'high'], true) ? (string)$request->query('sort') : 'new';

        $items = $all;
        if ($cat) {
            $items = $items->where('category', $cat);
        }
        if ($inStock) {
            $items = $items->where('status', MarketItem::LIVE);
        }
        if ($sort !== 'new') {
            // By price; "Ask the seller" (no price) last.
            $items = $items->sortBy(fn(MarketItem $i) => [$i->price === null ? 1 : 0, $sort === 'low' ? (float)$i->price : -(float)$i->price]);
        }
        if ($q !== '') {
            // Any word order, English or French, plurals, one typo: the Market's own search.
            $items = FeedService::search($q)->rank($items->values(), fn(MarketItem $i) => FeedService::fields($i));
        }
        $items = $items->values();
        $filtered = $q !== '' || $cat || $inStock;
        $page = max(1, min(50, (int)$request->query('page', 1)));
        $shown = $items->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();
        $shop->loadMissing('venue');

        return $this->page($request, 'home', [
            'items' => $shown,
            'found' => $items->count(),
            'total' => $total,
            'q' => $q,
            'categories' => $categories,
            'cat' => $cat,
            'sort' => $sort,
            'inStock' => $inStock,
            'filtered' => $filtered,
            'pageNo' => $page,
            'more' => $items->count() > $page * self::PER_PAGE,
            'canonical' => MarketSite::link(''),
            'ogImage' => $shop->shopfrontUrl() ?? $all->first()?->cover()?->ogUrl() ?? $shop->logoUrl(),
            'noindex' => $filtered || $page > 1,
        ]);
    }

    public function item(Request $request, string $code): Response
    {
        $shop = $this->shop($request);
        $item = MarketItem::with(['photos', 'auction', 'zamaSource.shop'])->where('shop_id', $shop->id)->where('code', $code)->first();
        if ($item) {
            $item->setRelation('shop', $shop);
        }
        if (!$item || !$item->isPublic()) {
            return $this->missing($request);
        }
        $this->shops->visit($item, $request->ip() . '|' . $request->userAgent());
        $settings = MarketSettings::all();
        $user = $this->user();
        $more = $this->items($shop)->where('id', '!=', $item->id)->take(8)->values();
        return $this->page($request, 'item', [
            'item' => $item,
            'auction' => $item->isAuction() ? $item->auction : null,
            'cover' => $item->cover(),
            'strongWarning' => $item->isDigital() && $settings['digital_warning'] && !$shop->isVerified(),
            'canOrder' => $item->orderable() && $shop->acceptsOrders(),
            'ownShop' => $user && $user->id === $shop->user_id,
            'more' => $more,
            'canonical' => MarketSite::link('i/' . $item->code),
            'openApp' => MarketLinks::openInApp('/i/' . $item->code, route('market.get-app', ['code' => $item->code])),
        ]);
    }

    public function about(Request $request): Response
    {
        $shop = $this->shop($request);
        $shop->loadMissing('venue');
        return $this->page($request, 'about', [
            'canonical' => MarketSite::link('about'),
            'openApp' => MarketLinks::openInApp('/s/' . $shop->slug, route('market.shop-app', ['slug' => $shop->slug])),
        ]);
    }

    /** For search engines: the shop's pages and every item. */
    public function sitemap(Request $request): Response
    {
        $shop = $this->shop($request);
        $urls = [['loc' => MarketSite::link(''), 'lastmod' => $shop->updated_at], ['loc' => MarketSite::link('about'), 'lastmod' => $shop->updated_at]];
        foreach ($this->items($shop) as $item) {
            $urls[] = ['loc' => MarketSite::link('i/' . $item->code), 'lastmod' => $item->updated_at];
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        foreach ($urls as $u) {
            $xml .= '<url><loc>' . e($u['loc']) . '</loc>' . ($u['lastmod'] ? '<lastmod>' . $u['lastmod']->toAtomString() . '</lastmod>' : '') . "</url>\n";
        }
        return response($xml . '</urlset>', 200, ['Content-Type' => 'application/xml; charset=utf-8']);
    }

    public function robots(Request $request): Response
    {
        $this->shop($request);
        $body = "User-agent: *\nDisallow: /cart\nDisallow: /checkout\nDisallow: /orders\nDisallow: /messages\nDisallow: /signin\nDisallow: /register\n"
            . 'Sitemap: ' . MarketSite::link('sitemap.xml') . "\n";
        return response($body, 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    /** Any other path of the website. */
    public function fallback(Request $request): Response
    {
        return $this->missing($request);
    }
}
