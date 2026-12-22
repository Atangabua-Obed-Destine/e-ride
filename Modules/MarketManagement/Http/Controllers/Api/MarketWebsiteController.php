<?php

namespace Modules\MarketManagement\Http\Controllers\Api;

use App\Lib\CustomDomains;
use App\Lib\PartnerAddresses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\MarketSite;
use Modules\MarketManagement\Service\ShopService;
use Throwable;

/**
 * The shop's website, owner only (not staff): its free address and its own domain
 * (App\Lib\CustomDomains): which domain, where it stands, checking the DNS and paying the fee.
 */
class MarketWebsiteController extends Controller
{
    public function __construct(protected ShopService $shops)
    {
    }

    public function show(Request $request): JsonResponse
    {
        $shop = $this->own($request);
        if ($shop instanceof JsonResponse) {
            return $shop;
        }
        return $this->ok($shop);
    }

    /** Sets the domain ('' removes it), then looks up its DNS. */
    public function domain(Request $request): JsonResponse
    {
        $shop = $this->own($request);
        if ($shop instanceof JsonResponse) {
            return $shop;
        }
        $address = MarketSite::addressOf($shop);
        $typed = trim((string)$request->input('domain', ''));
        if ($typed !== '' && !CustomDomains::allowed($address, $shop)) {
            return $this->fail('domain_not_allowed', $this->notAllowedReason($shop));
        }
        try {
            CustomDomains::set($address, $typed);
        } catch (ValidationException $e) {
            return $this->fail('domain', collect($e->errors())->flatten()->first() ?? translate('This domain cannot be used.'));
        }
        return $this->ok($shop);
    }

    public function check(Request $request): JsonResponse
    {
        $shop = $this->own($request);
        if ($shop instanceof JsonResponse) {
            return $shop;
        }
        $address = MarketSite::addressOf($shop);
        if ($address->custom_domain) {
            CustomDomains::checkDns($address);
            CustomDomains::forget($address->custom_domain);
        }
        return $this->ok($shop);
    }

    /** E-Ride's Mobile Money link for the fee (opened in the browser). */
    public function pay(Request $request): JsonResponse
    {
        $shop = $this->own($request);
        if ($shop instanceof JsonResponse) {
            return $shop;
        }
        $address = MarketSite::addressOf($shop);
        $back = PartnerAddresses::url($address, '/') ?? PartnerAddresses::mainUrl() . '/';
        try {
            $link = app(CustomDomains::class)->payLink($address, $request->user(), $back);
        } catch (ValidationException $e) {
            return $this->fail('domain_pay', collect($e->errors())->flatten()->first());
        } catch (Throwable $e) {
            report($e);
            return $this->fail('domain_pay', translate('Mobile Money is not available right now. Try again later.'));
        }
        return response()->json(responseFormatter(DEFAULT_200, ['link' => $link]));
    }

    /** The owner's shop with a website address, or the reason there is none. */
    private function own(Request $request): MarketShop|JsonResponse
    {
        if ($request->attributes->get('market_staff')) {
            return $this->fail('team_owner', translate('Only the shop owner can do this.'));
        }
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        if (!MarketSite::addressOf($shop)) {
            return $this->fail('no_website', translate('Your shop has a website once it is live and not a private seller.'));
        }
        return $shop;
    }

    private function ok(MarketShop $shop): JsonResponse
    {
        $address = MarketSite::addressOf($shop)->fresh();
        $s = CustomDomains::settings();
        $status = CustomDomains::status($address);
        $domain = $address->custom_domain;
        return response()->json(responseFormatter(DEFAULT_200, [
            'website' => MarketSite::url($shop),
            'free_address' => PartnerAddresses::covered($address) ? PartnerAddresses::url($address, '/') : null,
            'own_domain' => [
                'available' => $s['on'],
                'allowed' => CustomDomains::allowed($address, $shop),
                'not_allowed_reason' => $s['on'] && !CustomDomains::allowed($address, $shop) ? $this->notAllowedReason($shop) : null,
                'domain' => $domain,
                'status' => $status,
                'server_ip' => CustomDomains::serverIp(),
                'www_points' => $domain ? CustomDomains::wwwPoints($domain) : false,
                'checked_at' => $address->domain_checked_at?->toIso8601String(),
                'fee' => $address->domain_free ? 0 : $s['fee'],
                'months' => $s['months'],
                'free' => (bool)$address->domain_free,
                'paid_until' => $address->domain_paid_until?->toDateString(),
                'url' => $status === 'active' ? CustomDomains::url($address, '/') : null,
            ],
        ]));
    }

    private function notAllowedReason(MarketShop $shop): string
    {
        return $shop->isVerified()
            ? translate('Your own domain is for live shops.')
            : translate('Your own domain is for E-Ride Verified shops. Ask for the badge in your shop settings.');
    }

    private function fail(string $code, string $message): JsonResponse
    {
        return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => $code, 'message' => $message]]), 403);
    }
}
