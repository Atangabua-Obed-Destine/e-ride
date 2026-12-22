<?php

namespace App\Http\Middleware;

use App\Lib\CustomDomains;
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
 * - A Market shop's own domain (App\Lib\CustomDomains) serves its website while it works, and sends
 *   visitors to the free address when it does not; www. goes to the domain without it. The free
 *   address of a shop whose domain works sends visitors to the domain.
 * E-Ride's own address and everything when addresses are off: untouched.
 */
class PartnerHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $address = PartnerAddresses::fromHost($request->getHost());
        if ($address === null) {
            return $this->ownDomain($request, $next);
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
            if ($address->custom_domain && $this->movable($request) && CustomDomains::active($address, $owner)) {
                return redirect()->away(CustomDomains::url($address, $this->pathAndQuery($request)));
            }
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

    /** A host that is a partner's own domain (mamafons.cm), or the request untouched. */
    private function ownDomain(Request $request, Closure $next): Response
    {
        $host = strtolower(rtrim($request->getHost(), '.'));
        if (!$this->maybeOwnDomain($host)) {
            return $next($request);
        }
        $address = CustomDomains::match($host);
        if (!$address) {
            return $next($request);
        }
        $owner = PartnerAddresses::owner($address);
        $here = $this->pathAndQuery($request);
        if (!$owner || !CustomDomains::active($address, $owner)) {
            // Not paid, not verified any more or not set up yet: the free address still works.
            $free = $owner && $address->kind === 'market' ? PartnerAddresses::url($address, $here) : null;
            return redirect()->away($free ?? PartnerAddresses::mainUrl() . '/');
        }
        if (str_starts_with($host, 'www.')) {
            return redirect()->away(CustomDomains::url($address, $here), 301);
        }
        $brand = PartnerAddresses::brand($address, $owner);
        $brand['home'] = CustomDomains::url($address, '/');
        $request->attributes->set('partnerAddress', $address);
        $request->attributes->set('partnerBrand', $brand);
        $request->attributes->set('customDomain', $address->custom_domain);
        view()->share('hostPartner', $brand);
        return $next(\Modules\MarketManagement\Lib\MarketSite::rewrite($request, $address, $owner));
    }

    /** Not E-Ride's own address, an IP or a local name: worth looking up among partner domains. */
    private function maybeOwnDomain(string $host): bool
    {
        if ($host === '' || !str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        $main = strtolower((string)parse_url(PartnerAddresses::mainUrl(), PHP_URL_HOST));
        return $host !== $main && $host !== 'www.' . $main;
    }

    /** A page view that can move to another address (not a form being sent, not a certificate check). */
    private function movable(Request $request): bool
    {
        return ($request->isMethod('GET') || $request->isMethod('HEAD'))
            && !str_starts_with(ltrim($request->path(), '/'), '.well-known/');
    }

    private function pathAndQuery(Request $request): string
    {
        $path = trim($request->path(), '/');
        $query = $request->getQueryString();
        return ($path === '' ? '' : $path) . ($query ? '?' . $query : '');
    }
}
