<?php

namespace App\Http\Controllers;

use App\Lib\LandingWords;
use App\Lib\LegalWords;
use App\Lib\WebAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Modules\BusinessManagement\Lib\PolicyPages;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Service\AccountClosing;

/**
 * The website's Terms, Privacy policy and Refund policy, and closing an account without the app
 * (the app stores ask for that page). English and French.
 */
class LegalPageController extends Controller
{
    /** Address of each page => its key in the settings. */
    public const PAGES = ['terms' => 'terms_and_conditions', 'privacy' => 'privacy_policy', 'refund-policy' => 'refund_policy'];

    private const CLOSING = 'closing_account';
    private const CLOSING_MINUTES = 10;

    public function terms(Request $request): Response
    {
        return $this->policy($request, 'terms');
    }

    public function privacy(Request $request): Response
    {
        return $this->policy($request, 'privacy');
    }

    public function refund(Request $request): Response
    {
        return $this->policy($request, 'refund-policy');
    }

    private function policy(Request $request, string $page): Response
    {
        $key = self::PAGES[$page];
        // ?draft=1: the next text, for the team only.
        $staff = $request->boolean('draft') ? Auth::guard('web')->user() : null;
        $draft = $staff && Gate::forUser($staff)->allows('business_view') ? PolicyPages::draft($key) : null;
        $now = $draft ?? PolicyPages::published($key);
        $before = !$draft && $now ? PolicyPages::untilThen($now) : null;
        $old = $before !== null && $request->boolean('before');
        [$text, $contents] = $this->contents((string)(PolicyPages::in($old ? $before : $now, $this->lang($request))['long_description'] ?? ''));
        return $this->page($request, 'landing-page.policy', compact('page', 'key', 'draft', 'now', 'before', 'old', 'text', 'contents'));
    }

    // ================================================================== closing an account

    public function showClose(Request $request): Response
    {
        app()->setLocale($this->lang($request)); // what stops it is said in the page's language
        $user = $this->proved($request);
        return $this->page($request, 'landing-page.close-account', ['step' => $user ? 'sure' : 'form', 'user' => $user, 'closing' => AccountClosing::settings(),
            'info' => $user ? app(AccountClosing::class)->info($user) : null]);
    }

    /** The phone and password of the account: the same rules for wrong passwords as the app. */
    public function check(Request $request): RedirectResponse
    {
        $t = new LegalWords($this->lang($request));
        app()->setLocale($t->lang);
        $data = $request->validate(['phone' => 'required|string|max:30', 'password' => 'required|string|max:100', 'type' => 'required|in:customer,driver']);
        $back = fn(string $words) => redirect()->route('close-account')->withInput($request->only('phone', 'type'))->withErrors(['phone' => $words]);
        if ($closed = AccountClosing::aboutSignIn(WebAccount::normalizePhone($data['phone']), $data['password'], $data['type'])) {
            return $back($closed);
        }
        $user = WebAccount::check($data['phone'], $data['password'], $data['type']);
        if (is_array($user)) {
            return $back(match ($user[0]) {
                'otp_user' => $t('code_user'),
                'inactive' => $t('inactive'),
                'blocked' => $t('blocked', ['n' => $user[1]]),
                default => $t('wrong'),
            });
        }
        $request->session()->regenerate();
        $request->session()->put(self::CLOSING, ['id' => $user->id, 'until' => now()->addMinutes(self::CLOSING_MINUTES)->timestamp]);
        return redirect()->route('close-account');
    }

    public function close(Request $request, AccountClosing $closing): Response|RedirectResponse
    {
        $user = $this->proved($request);
        if ($request->input('sure') !== '1') {
            $request->session()->forget(self::CLOSING);
            return redirect()->route('close-account');
        }
        if (!$user || $closing->stops($user)) {
            return redirect()->route('close-account');
        }
        $closure = $closing->close($user, 'web');
        $request->session()->forget(self::CLOSING);
        return $this->page($request, 'landing-page.close-account', ['step' => 'done', 'closure' => $closure, 'closing' => AccountClosing::settings()]);
    }

    /** The person who just gave the right password, for a few minutes. */
    private function proved(Request $request): ?User
    {
        $p = $request->session()->get(self::CLOSING);
        return $p && $p['until'] >= now()->timestamp ? User::find($p['id']) : null;
    }

    // ================================================================== shared

    private function page(Request $request, string $view, array $data): Response
    {
        $t = new LegalWords($this->lang($request));
        app()->setLocale($t->lang);
        $phone = preg_replace('/\D+/', '', (string)(businessConfig('business_support_phone')?->value ?: businessConfig('business_contact_phone', BUSINESS_INFORMATION)?->value));
        $favicon = getSession('favicon');
        return response()->view($view, $data + [
            't' => $t,
            'theme' => LandingPageController::theme(),
            'whatsapp' => fn(string $text = '') => $phone !== '' ? 'https://wa.me/' . $phone . ($text !== '' ? '?text=' . rawurlencode($text) : '') : null,
            'pages' => array_filter(self::PAGES, fn($key) => PolicyPages::published($key) !== null),
            'favicon' => $favicon ? dynamicStorage(path: 'storage/app/public/business/' . $favicon) : dynamicAsset(path: 'public/landing-page/assets/img/favicon.png'),
        ]);
    }

    /** ?lang=, else what they chose on the site, else the browser's. Kept for the other pages. */
    private function lang(Request $request): string
    {
        $lang = $request->query('lang');
        if (in_array($lang, LandingWords::LANGS, true)) {
            $request->session()->put('site_lang', $lang);
            $request->session()->put('bus_lang', $lang);
            return $lang;
        }
        $lang = $request->session()->get('site_lang') ?? $request->session()->get('bus_lang');
        if (in_array($lang, LandingWords::LANGS, true)) {
            return $lang;
        }
        return str_starts_with(strtolower((string)$request->getPreferredLanguage(['en', 'fr'])), 'fr') ? 'fr' : 'en';
    }

    /** The text with an address on each heading, and the list of them. */
    private function contents(string $html): array
    {
        $list = [];
        $html = preg_replace_callback('/<h2\b[^>]*>(.*?)<\/h2>/is', function ($m) use (&$list) {
            $id = 'p' . (count($list) + 1);
            $list[$id] = trim(html_entity_decode(strip_tags($m[1])));
            return '<h2 id="' . $id . '">' . $m[1] . '</h2>';
        }, $html);
        return [$html, count($list) > 3 ? $list : []];
    }
}
