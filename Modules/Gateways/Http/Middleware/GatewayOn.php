<?php

namespace Modules\Gateways\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Gateways\Entities\Setting;

/**
 * payment/{gateway}/…: answers only for a payment gateway that is switched on. E-Ride uses
 * Fapshi; the other gateways' pages came with the platform and stay shut while they are off.
 */
class GatewayOn
{
    private const NAMES = ['sslcommerz' => 'ssl_commerz', 'razor-pay' => 'razor_pay', 'senang-pay' => 'senang_pay',
        'flutterwave-v3' => 'flutterwave', 'paymob' => 'paymob_accept'];

    public function handle(Request $request, Closure $next)
    {
        $slug = (string)$request->segment(2);
        // Payments already begun must finish even if Fapshi is switched off meanwhile.
        if ($slug === 'fapshi') {
            return $next($request);
        }
        $name = self::NAMES[$slug] ?? str_replace('-', '_', $slug);
        abort_unless(Setting::where('settings_type', PAYMENT_CONFIG)->where('key_name', $name)->where('is_active', 1)->exists(), 404);
        return $next($request);
    }
}
