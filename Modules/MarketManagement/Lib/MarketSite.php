<?php

namespace Modules\MarketManagement\Lib;

use App\Lib\CustomDomains;
use App\Lib\PartnerAddresses;
use App\Models\PartnerAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\UserManagement\Entities\User;

/**
 * A Market shop's own website, on its partner address ({slug}.eride.innovakickstarter.com):
 * its catalogue with clean links (/, /i/{code}, /about, /cart...). Customers sign in there with
 * their E-Ride account (guard site_web) to chat with the shop and send orders; contact stays
 * inside E-Ride, no phone number is shown.
 *
 * App\Http\Middleware\PartnerHost hands every request of a shop's address to rewrite(), which
 * points it at the routes under /_site (Modules/MarketManagement/Routes/web.php). Those routes
 * answer only requests rewritten here: /_site on any other address is a 404.
 */
class MarketSite
{
    public const PREFIX = '_site';
    public const GUARD = 'site_web';

    /** The shop's website address: its own domain when that works, else its free address (once the certificate covers it), or null. */
    public static function url(MarketShop $shop, string $path = '/'): ?string
    {
        $address = self::addressOf($shop);
        if (!$address) {
            return null;
        }
        if ($address->custom_domain && CustomDomains::active($address, $shop)) {
            return CustomDomains::url($address, $path);
        }
        return PartnerAddresses::covered($address) ? PartnerAddresses::url($address, $path) : null;
    }

    /** The shop's address, made the first time it is needed; null for private sellers or when addresses are off. */
    public static function addressOf(MarketShop $shop): ?PartnerAddress
    {
        if ($shop->isPrivate() || !$shop->isLive() || !PartnerAddresses::on()) {
            return null;
        }
        return PartnerAddresses::for('market', $shop);
    }

    /** The request, pointed at the website's routes ("/i/ab12" → "/_site/i/ab12"). */
    public static function rewrite(Request $request, PartnerAddress $address, MarketShop $shop): Request
    {
        $path = trim($request->path(), '/');
        // A link to the inner path (a redirect built from the rewritten request) is the same page.
        if ($path === self::PREFIX || str_starts_with($path, self::PREFIX . '/')) {
            $path = trim(substr($path, strlen(self::PREFIX)), '/');
        }
        $query = $request->server->get('QUERY_STRING');
        $server = $request->server->all();
        $server['REQUEST_URI'] = '/' . self::PREFIX . ($path === '' ? '' : '/' . $path) . ($query ? '?' . $query : '');
        unset($server['PATH_INFO']);
        $inner = $request->duplicate(null, null, null, null, null, $server);
        $inner->attributes->set('marketSiteShop', $shop);
        $inner->attributes->set('marketSiteAddress', $address);
        app()->instance('request', $inner);
        Facade::clearResolvedInstance('request');
        return $inner;
    }

    /** The shop of the website this request is on (null anywhere else). */
    public static function shop(?Request $request = null): ?MarketShop
    {
        $shop = ($request ?? request())?->attributes->get('marketSiteShop');
        return $shop instanceof MarketShop ? $shop : null;
    }

    /** A link on the current website: link('i/ab12') → https://romz.eride.innovakickstarter.com/i/ab12. */
    public static function link(string $path = '', array $query = []): string
    {
        $query = array_filter($query, fn($v) => $v !== null && $v !== '' && $v !== false);
        return request()->getSchemeAndHttpHost() . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : '');
    }

    /** The customer signed in on this website (an active E-Ride customer), or null. */
    public static function user(): ?User
    {
        $user = Auth::guard(self::GUARD)->user();
        return $user instanceof User && $user->user_type === CUSTOMER && $user->is_active ? $user : null;
    }

    // ---- the cart, kept in the website's session (one shop per address) ----------------------

    /** @return array<int, array{item: string, colour: ?string, size: ?string, qty: int}> */
    public static function cart(): array
    {
        return array_values(array_filter((array)session('site_cart', []), fn($l) => is_array($l) && isset($l['item'], $l['qty'])));
    }

    public static function saveCart(array $lines): void
    {
        session(['site_cart' => array_values(array_slice($lines, 0, 50))]);
    }

    public static function cartCount(): int
    {
        return array_sum(array_map(fn($l) => (int)$l['qty'], self::cart()));
    }
}
