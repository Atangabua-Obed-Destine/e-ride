<?php

namespace Modules\MarketManagement\Http\Controllers\Web\Site;

use App\Lib\ShareLooks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\MarketManagement\Entities\MarketConversation;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\MarketSite;
use Modules\MarketManagement\Lib\MarketSiteWords;
use Modules\UserManagement\Entities\User;

/** What every page of a shop's website shares: the shop, its words, the header (cart, messages, account). */
abstract class SiteBase extends Controller
{
    protected function shop(Request $request): MarketShop
    {
        return MarketSite::shop($request) ?? abort(404);
    }

    protected function words(Request $request): array
    {
        return MarketSiteWords::for($request);
    }

    protected function user(): ?User
    {
        return MarketSite::user();
    }

    protected function page(Request $request, string $view, array $data = [], int $status = 200): Response
    {
        $shop = $this->shop($request);
        $user = $this->user();
        $response = response()->view('marketmanagement::site.' . $view, array_merge([
            't' => $this->words($request),
            'shop' => $shop,
            'user' => $user,
            'cartCount' => MarketSite::cartCount(),
            'unread' => $user ? (int)MarketConversation::where('buyer_id', $user->id)->where('shop_id', $shop->id)->sum('buyer_unread') : 0,
            'look' => ShareLooks::page('market', $shop->id),
            'link' => fn(string $path = '', array $query = []) => MarketSite::link($path, $query),
        ], $data), $status);
        // Signed-in pages are the customer's own: never kept by a browser or a proxy.
        return $user ? $response->header('Cache-Control', 'private, no-store') : $response;
    }

    protected function missing(Request $request): Response
    {
        return $this->page($request, 'missing', [], 404)->header('X-Robots-Tag', 'noindex');
    }

    /** The shop's public items, newest first (kept a minute: the website is read far more than it changes). */
    protected function items(MarketShop $shop)
    {
        $items = Cache::remember('market_site:items:' . $shop->id, 60, fn() => MarketItem::with(['photos', 'zamaSource.shop'])
            ->where('shop_id', $shop->id)->whereIn('status', MarketItem::PUBLIC)->where('zama_only', false)
            ->latest()->limit(500)->get());
        return $items->each(fn(MarketItem $i) => $i->setRelation('shop', $shop))->filter(fn(MarketItem $i) => $i->isPublic())->values();
    }

    /** The first message of a service's refusal (ValidationException), in the page's words when it is a known one. */
    protected function reason(ValidationException $e): string
    {
        return (string)(collect($e->errors())->flatten()->first() ?? '');
    }

    /** "/cart" or "/i/ab12" from ?next=, only paths of this website. */
    protected function safeNext(?string $next, string $fallback = ''): string
    {
        $next = (string)$next;
        if ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//') && !str_contains($next, '\\')) {
            return MarketSite::link(ltrim($next, '/'));
        }
        return MarketSite::link($fallback);
    }

    protected function to(string $path, array $query = []): RedirectResponse
    {
        return redirect()->to(MarketSite::link($path, $query));
    }
}
