<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';


    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::middleware('web')
                ->group(base_path('routes/web.php'));

            Route::prefix('api')
                ->middleware('api')
                ->group(base_path('routes/api.php'));

            // An address that does not exist (a missing picture, a robot): answered at once. Without
            // this, the framework first rebuilds all of our 1,900 routes to look for another method,
            // seconds of the whole server for each one, while customers wait.
            Route::any('{nowhere}', static fn() => abort(404))->where('nowhere', '.*')->fallback()->name('nowhere');
        });

    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        // The whole API, per caller. Keyed by the bearer token, not the IP: a Wi-Fi,
        // an office or a mobile carrier (carrier-grade NAT) puts many phones behind
        // one public IP. The per-IP limit is only a flood ceiling.
        RateLimiter::for('api', function (Request $request) {
            $limits = [Limit::perMinute(6000)->by('ip:' . $request->ip())];
            if ($token = $request->bearerToken()) {
                $limits[] = Limit::perMinute(1000)->by('token:' . sha1($token));
            }
            return $limits;
        });

        // Signing in. Counted per phone number first: many phones share one mobile-operator
        // address (carrier-grade NAT), so the per-address ceilings stay high.
        $phone = fn(Request $request) => preg_replace('/\D/', '', (string)($request->input('phone_or_email') ?? $request->input('phone'))) ?: 'none';
        RateLimiter::for('sign-in', fn(Request $request) => [
            Limit::perMinute(12)->by('sign-in:' . $phone($request) . ':' . $request->ip()),
            Limit::perMinute(40)->by('sign-in-phone:' . $phone($request)),
            Limit::perMinute(200)->by('sign-in-ip:' . $request->ip()),
        ]);
        // Each code sent costs an SMS.
        RateLimiter::for('send-code', fn(Request $request) => [
            Limit::perHour(6)->by('send-code:' . $phone($request)),
            Limit::perHour(120)->by('send-code-ip:' . $request->ip()),
        ]);
        RateLimiter::for('check-code', fn(Request $request) => [
            Limit::perMinutes(10, 15)->by('check-code:' . $phone($request)),
            Limit::perMinute(200)->by('check-code-ip:' . $request->ip()),
        ]);
        // Address search and routes: each may be a paid Google call, and they need no sign-in.
        RateLimiter::for('maps', fn(Request $request) => $request->bearerToken()
            ? [Limit::perMinute(120)->by('maps:' . sha1($request->bearerToken())), Limit::perMinute(1200)->by('maps-ip:' . $request->ip())]
            : [Limit::perMinute(200)->by('maps-ip-guest:' . $request->ip())]);
        RateLimiter::for('estimates', fn(Request $request) => Limit::perMinute(60)->by('estimates:' . (auth('api')->id() ?? $request->ip())));
    }
}
