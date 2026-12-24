<?php

namespace Modules\MarketManagement\Http\Controllers\Web\Site;

use App\Lib\WebAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Modules\MarketManagement\Lib\MarketSite;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Lib\Consents;

/**
 * Signing in on a shop's website with the E-Ride account (phone and password, as in the app), and
 * creating one. Its own sign-in (guard site_web) on the shop's own address: never the admin's or a partner's.
 */
class SiteAccountController extends SiteBase
{
    public function showSignIn(Request $request): Response|RedirectResponse
    {
        if ($this->user()) {
            return redirect()->to($this->safeNext($request->query('next')));
        }
        return $this->page($request, 'signin', ['mode' => 'signin', 'next' => $this->cleanNext($request->query('next')), 'noindex' => true]);
    }

    public function signIn(Request $request): RedirectResponse
    {
        $t = $this->words($request);
        $data = $request->validate(['phone' => 'required|string|max:30', 'password' => 'required|string|max:100', 'next' => 'nullable|string|max:300']);
        $result = WebAccount::check($data['phone'], $data['password']);
        if (is_array($result)) {
            $message = $result[0] === 'blocked' ? str_replace(':min', (string)$result[1], $t['blocked']) : $t[$result[0]];
            return $this->to('signin', ['next' => $this->cleanNext($data['next'] ?? null)])
                ->withInput($request->only('phone'))->withErrors(['phone' => $message]);
        }
        $this->signInAs($request, $result);
        return redirect()->to($this->safeNext($data['next'] ?? null));
    }

    public function showRegister(Request $request): Response|RedirectResponse
    {
        if ($this->user()) {
            return redirect()->to($this->safeNext($request->query('next')));
        }
        return $this->page($request, 'signin', ['mode' => 'register', 'next' => $this->cleanNext($request->query('next')), 'noindex' => true]);
    }

    public function register(Request $request): RedirectResponse
    {
        $t = $this->words($request);
        $next = $this->cleanNext($request->input('next'));
        $back = fn(string $field, string $message) => $this->to('register', ['next' => $next])
            ->withInput($request->only('name', 'phone', 'offers_ok'))->withErrors([$field => $message]);
        if (Consents::refused($request)) {
            return $back('terms_ok', $t['terms_needed']);
        }
        $name = trim(preg_replace('/\s+/', ' ', (string)$request->input('name')));
        $password = (string)$request->input('password');
        if (mb_strlen($name) < 3 || mb_strlen($name) > 120) {
            return $back('name', $t['name_invalid']);
        }
        if (strlen($password) < 8 || strlen($password) > 100) {
            return $back('password', $t['password_short']);
        }
        $result = WebAccount::create($name, (string)$request->input('phone'), $password, $t['lang']);
        if (is_string($result)) {
            return $back('phone', $t[$result]);
        }
        Consents::fromSignUp($result->id, $request, 'shop_web');
        $this->signInAs($request, $result);
        return redirect()->to($this->safeNext($next));
    }

    public function signOut(Request $request): RedirectResponse
    {
        Auth::guard(MarketSite::GUARD)->logout();
        $request->session()->forget('site_cart');
        $request->session()->regenerateToken();
        return $this->to('');
    }

    protected function signInAs(Request $request, User $user): void
    {
        Auth::guard(MarketSite::GUARD)->login($user, true);
        $request->session()->regenerate();
    }

    /** "/cart" kept for after signing in; anything else is dropped. */
    protected function cleanNext(mixed $next): ?string
    {
        $next = (string)$next;
        return $next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//') && !str_contains($next, '\\') ? mb_substr($next, 0, 300) : null;
    }
}
