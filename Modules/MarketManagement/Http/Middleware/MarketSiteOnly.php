<?php

namespace Modules\MarketManagement\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\MarketManagement\Lib\MarketSite;
use Symfony\Component\HttpFoundation\Response;

/**
 * The website routes (/_site/...) answer only on a shop's own address, where PartnerHost has
 * rewritten the request (MarketSite::rewrite). Anywhere else they do not exist.
 * With "auth", the page needs the customer signed in: to the sign-in page, then back.
 */
class MarketSiteOnly
{
    public function handle(Request $request, Closure $next, ?string $auth = null): Response
    {
        if (!MarketSite::shop($request)) {
            abort(404);
        }
        if ($auth === 'auth' && !MarketSite::user()) {
            if ($request->expectsJson()) {
                return response()->json(['signed_in' => false], 401);
            }
            $back = $request->isMethod('GET') ? '/' . ltrim(substr(trim($request->path(), '/'), strlen(MarketSite::PREFIX)), '/') : null;
            return redirect()->to(MarketSite::link('signin', ['next' => $back]));
        }
        return $next($request);
    }
}
