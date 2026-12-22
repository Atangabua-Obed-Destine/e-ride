<?php

namespace App\Http\Middleware;

use App\Lib\PartnerAddresses;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A partner's own address (posinnova's HostBusiness): finds the partner from the host and shares it
 * with the request ("partnerAddress", "partnerBrand") and the views ($hostPartner).
 *
 * - "/" opens the partner's public page (store menu, bus departures), else its sign-in.
 * - "/login" opens its portal's sign-in.
 * - The admin panel and other partners' portals go back to E-Ride's own address.
 * - A name nobody has goes to E-Ride's own address.
 * E-Ride's own address and everything when addresses are off: untouched.
 */
class PartnerHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $address = PartnerAddresses::fromHost($request->getHost());
        if ($address === null) {
            return $next($request);
        }
        $main = PartnerAddresses::mainUrl();
        $owner = $address ? PartnerAddresses::owner($address) : null;
        if (!$owner) {
            return redirect()->away($main . '/');
        }
        $brand = PartnerAddresses::brand($address, $owner);
        $request->attributes->set('partnerAddress', $address);
        $request->attributes->set('partnerBrand', $brand);
        view()->share('hostPartner', $brand);

        // A Market shop's address is its website: every path is one of its pages.
        if ($address->kind === 'market') {
            return $next(\Modules\MarketManagement\Lib\MarketSite::rewrite($request, $address, $owner));
        }

        $path = trim($request->path(), '/');
        $query = $request->getQueryString();
        if ($path === '') {
            return redirect()->to($brand['home'] ?? $brand['login']);
        }
        if ($path === 'login') {
            return redirect()->to($brand['login'] . ($query ? '?' . $query : ''));
        }
        if (!PartnerAddresses::pathAllowed($address->kind, $path)) {
            if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
                return redirect()->away($main . '/' . $path . ($query ? '?' . $query : ''));
            }
            abort(404);
        }
        return $next($request);
    }
}
