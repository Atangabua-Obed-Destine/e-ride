<?php

namespace Modules\AdminModule\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\AdminModule\Lib\AdminGate;

class AdminMiddleware
{
    /**
     * Staff only, still active, and only where their role lets them (AdminGate).
     *
     * @param Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        $user = auth()->user();
        if (!$user || !in_array($user->user_type, ADMIN_USER_TYPES, true)) {
            return redirect(route('admin.auth.login'));
        }
        // Switched off while signed in: out at once, not at the next sign-in.
        if (!$user->is_active) {
            auth()->guard('web')->logout();
            $request->session()->invalidate();
            return redirect(route('admin.auth.login'));
        }
        if ($user->user_type !== 'super-admin'
            && !AdminGate::allows($request->path(), !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true))) {
            abort(403, translate('Your account cannot open this page. Ask head office for access.'));
        }
        return $next($request);
    }
}
