<?php
/*
 * Yes to the terms and yes or no to offers: asked at sign-up in the app and on the websites once the terms are
 * published, asked once from people who had an account before, changed in the settings, and an offer reaches only
 * the people who said yes. Then the policy pages: drafts, yellow marks, the day a new text applies, and closing
 * an account on the website. Rolled back.
 *   php tests/Accounts/consents_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\BusinessManagement\Lib\PolicyPages;
use Modules\UserManagement\Entities\AccountClosure;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Lib\Consents;
use Modules\UserManagement\Service\AccountClosing;

run(function () {
    Storage::fake('public');
    Storage::fake('papers');
    $sent = [];
    Http::fake(function ($request) use (&$sent) {
        str_contains($request->url(), 'fcm.googleapis.com') && $sent[] = $request->data();
        return Http::response(['access_token' => 't', 'expires_in' => 3600], 200);
    });
    app()->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, fn() => new class { public function handle($r, $n, ...$x) { return $n($r); } });
    $boss = User::where('user_type', 'super-admin')->first() ?? person('Head Office', 'super-admin');
    DB::table('business_settings')->where('settings_type', PAGES_SETTINGS)->whereIn('key_name', ['terms_and_conditions', 'privacy_policy'])->delete();
    DB::table('policy_drafts')->delete();
    $fresh = function () { \App\Lib\BusinessSettingCache::flush(); \Illuminate\Support\Facades\Cache::flush(); };
    $fresh();
    // A visitor of the website, who keeps their session.
    $session = null;
    $web = function (string $method, string $uri, array $data = []) use (&$session) {
        app('auth')->forgetGuards();
        app('auth')->shouldUse('web');
        app()->setLocale('en');
        app()->forgetInstance('session');
        app()->forgetInstance('session.store');
        $r = Request::create($uri, $method, $data, $session ? [config('session.cookie') => $session] : [], [], ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $response = app(Illuminate\Contracts\Http\Kernel::class)->handle($r);
        return [$response->getStatusCode(), (string)$response->getContent(), $response, $r];
    };
    $phone = fn() => '+2376' . random_int(10000000, 99999999);
    $signUp = fn(array $more, string $side = 'customer') => api('POST', "/api/$side/auth/registration", $more + ['first_name' => 'Ma', 'last_name' => 'Bih', 'password' => 'a-good-password', 'phone' => $phone(), 'gender' => 'female', 'email' => uniqid() . '@test.invalid']);
    $rows = fn(string $id) => DB::table('user_consents')->where('user_id', $id)->orderBy('id')->get(['kind', 'given', 'version', 'source'])->map(fn($r) => (array)$r)->all();

    // 1. Nothing published: nothing asked.
    [, $b] = api('GET', '/api/customer/configuration');
    check('no terms yet: the app does not ask', ($b['ask_terms'] ?? null) === false, $b['ask_terms'] ?? 'missing');
    [$code, $b] = $signUp(['phone' => $p = $phone()]);
    $early = User::where('phone', $p)->first();
    check('people sign up as before', $code === 200 && $early && $rows($early->id) === [], $b);
    [$code, $html] = $web('GET', '/terms');
    check('the page says it is being written', $code === 200 && str_contains($html, 'being written') && str_contains($html, 'noindex'), $code);
    [, $html] = $web('GET', '/bus/register');
    check('no boxes on the bus website either', !str_contains($html, 'terms_ok'));

    // 2. A draft: only the team sees it.
    $page = 'admin/business/pages-media/business-page';
    $text = ['type' => 'terms_and_conditions', 'short_description' => 'The rules', 'long_description' => '<h2>One</h2><p>Text <mark>price to fill in</mark></p><h2>Two</h2><h2>Three</h2><h2>Four</h2>',
        'short_description_fr' => 'Les règles', 'long_description_fr' => '<h2>Un</h2><p>Texte en français</p>'];
    admin('POST', "/$page/update", $text + ['do' => 'draft'], $boss);
    $fresh();
    check('saved as a draft', PolicyPages::draft('terms_and_conditions') !== null && PolicyPages::published('terms_and_conditions') === null);
    [, $html] = $web('GET', '/terms?draft=1');
    check('a visitor cannot read it', !str_contains($html, 'price to fill in'));
    [, $b] = api('GET', '/api/customer/configuration');
    check('nor does the app get it', !str_contains(json_encode($b), 'price to fill in'));
    [$code, $html] = admin('GET', '/terms?draft=1', [], $boss);
    check('the team can, as a page', $code === 200 && str_contains($html, 'price to fill in') && str_contains($html, 'only the team'), $code);
    [$code, $html] = admin('GET', "/$page?type=terms_and_conditions", [], $boss);
    check('the form holds the draft and counts what is yellow', $code === 200 && str_contains($html, '1 parts are still marked') && str_contains($html, 'price to fill in'), $code);
    admin('POST', "/$page/update", $text + ['do' => 'publish'], $boss);
    $fresh();
    check('not published while something is yellow', PolicyPages::published('terms_and_conditions') === null && PolicyPages::draft('terms_and_conditions') !== null);

    // 3. Published.
    $text['long_description'] = str_replace(['<mark>', '</mark>'], '', $text['long_description']);
    admin('POST', "/$page/update", $text + ['do' => 'publish'], $boss);
    $fresh();
    $version = Consents::version();
    check('published, and the draft is gone', $version !== null && PolicyPages::draft('terms_and_conditions') === null, $version);
    [$code, $html] = $web('GET', '/terms');
    check('everybody reads it, with its list of headings', $code === 200 && str_contains($html, 'price to fill in') && str_contains($html, 'href="#p3"') && !str_contains($html, 'name="robots"'), $code);
    [, $html] = $web('GET', '/terms?lang=fr');
    check('in French', str_contains($html, 'Texte en français') && str_contains($html, "Conditions d&#039;utilisation"));

    // 4. Signing up.
    [, $b] = api('GET', '/api/driver/configuration');
    check('now both apps ask', ($b['ask_terms'] ?? null) === true && (api('GET', '/api/customer/configuration')[1]['ask_terms'] ?? null) === true);
    [$code, $b] = $signUp(['phone' => $p = $phone(), 'terms_ok' => 0, 'offers_ok' => 1]);
    check('the box not ticked: no account', $code === 403 && $b['response_code'] === 'terms_403' && !User::where('phone', $p)->exists(), $b);
    [$code, $b] = $signUp(['phone' => $p = $phone(), 'terms_ok' => 1, 'offers_ok' => 0]);
    $no = User::where('phone', $p)->first();
    check('ticked, offers refused: both kept with the version', $code === 200 && $rows($no->id) === [['kind' => 'terms', 'given' => 1, 'version' => $version, 'source' => 'app'], ['kind' => 'offers', 'given' => 0, 'version' => null, 'source' => 'app']] && (int)$no->offers_ok === 0, [$b, $no ? $rows($no->id) : null]);
    [$code, $b] = $signUp(['phone' => $p = $phone(), 'terms_ok' => 1, 'offers_ok' => 1]);
    $yes = User::where('phone', $p)->first();
    check('and offers accepted', $code === 200 && (int)$yes?->offers_ok === 1, $b);
    [$code, $b] = $signUp(['phone' => $p = $phone()]);
    $old = User::where('phone', $p)->first();
    check('an older app still signs people up', $code === 200 && $old && $rows($old->id) === [], $b);

    // 5. Asked once from people who had an account.
    [, $b] = api('GET', '/api/customer/info', [], $old);
    check('the profile says that they are to be asked', ($b['data']['ask_terms'] ?? null) === true && array_key_exists('offers_ok', $b['data']) && $b['data']['offers_ok'] === null, $b['data'] ?? $b);
    [$code] = api('POST', '/api/user/consents', ['terms' => 0], $old);
    check('no is no answer to the terms', $code === 403 && Consents::stillToAsk($old->id));
    [$code, $b] = api('POST', '/api/user/consents', ['terms' => 1, 'offers' => 0], $old);
    check('answered', $code === 200 && $b['data'] === ['ask_terms' => false, 'offers_ok' => false], $b);
    [, $b] = api('GET', '/api/customer/info', [], $old->fresh());
    check('and not asked again', $b['data']['ask_terms'] === false);
    [, $b] = api('POST', '/api/user/consents', ['offers' => 1], $old->fresh());
    check('offers can be switched on later', $b['data']['offers_ok'] === true && count($rows($old->id)) === 3);
    api('POST', '/api/user/consents', ['offers' => 0], $old->fresh());
    $driver = person('Fon', 'driver');
    [$code, $b] = api('GET', '/api/driver/info', [], $driver);
    check('drivers are asked too', $code === 200 && ($b['data']['ask_terms'] ?? null) === true, $b);
    api('POST', '/api/user/consents', ['terms' => 1], $driver);
    check('and answer from their app', $rows($driver->id)[0]['source'] === 'driver_app');

    // 6. On the websites.
    [, $html] = $web('GET', '/bus/register');
    check('the boxes are there, not ticked', str_contains($html, 'name="terms_ok" value="1" required') && !preg_match('/name="(terms|offers)_ok" value="1"[^>]*checked/', $html));
    $form = ['name' => 'Che Awah', 'password' => 'a-good-password'];
    $web('POST', '/bus/register', $form + ['phone' => $p = $phone(), 'terms_ok' => '0', 'offers_ok' => '0']);
    check('no account without the terms', !User::where('phone', $p)->exists());
    [$code, , $r] = $web('POST', '/bus/register', $form + ['phone' => $p = $phone(), 'terms_ok' => '1', 'offers_ok' => '1']);
    $bus = User::where('phone', $p)->first();
    check('with them, kept as said on the bus website', $bus && (int)$bus->offers_ok === 1 && $rows($bus->id)[0]['source'] === 'bus_web', [$code, $r->headers->get('Location')]);

    // 7. Offers go only to who said yes.
    foreach ([$yes, $no, $old, $early, $driver] as $i => $u) {
        DB::table('users')->where('id', $u->id)->update(['fcm_token' => 'tok-' . $i]);
    }
    DB::table('users')->whereNotIn('id', [$yes->id, $no->id, $old->id, $early->id, $driver->id])->update(['fcm_token' => null]);
    $to = fn() => collect($sent)->map(fn($d) => $d['message']['token'] ?? $d['message']['topic'] ?? '?')->sort()->values()->all();
    config(['app.mode' => 'live']);
    $push = fn(array $more) => \Modules\ZoneManagement\Service\CityBroadcast::send(...$more);
    $sent = [];
    $push(['cityIds' => null, 'audience' => ['customers', 'drivers'], 'title' => 'Half price', 'text' => 'Today', 'offer' => true]);
    $listed = DB::table('app_notifications')->where('title', 'Half price')->pluck('user_id')->all();
    check('an offer reaches only the one who said yes', $listed === [$yes->id] || $to() === ['tok-0'], [$listed, $to()]);
    admin('POST', '/admin/promotion/send-notification/store', ['name' => 'Fair on Saturday', 'description' => 'Come', 'targeted_users' => ['customers'], 'kind' => 'offer'], $boss);
    app()->terminate();
    check('from the admin form too', DB::table('send_notifications')->where('name', 'Fair on Saturday')->value('kind') === 'offer'
        && array_diff(DB::table('app_notifications')->where('title', 'Fair on Saturday')->pluck('user_id')->all(), [$yes->id]) === [], DB::table('app_notifications')->where('title', 'Fair on Saturday')->pluck('user_id'));
    [$code, $html] = admin('GET', '/admin/promotion/send-notification', [], $boss);
    check('the form tells offers from service messages', $code === 200 && str_contains($html, 'value="service"') && str_contains($html, 'Only the people who said yes'), $code);
    [$code, $html] = admin('GET', '/admin/customer/show/' . $yes->id, [], $boss);
    check('staff see what they agreed to', $code === 200 && str_contains($html, 'Agreed to the terms on'), $code);

    // 8. A new text with a day to come.
    $new = ['long_description' => '<h2>One</h2><p>The new rule</p>', 'long_description_fr' => '<p>La nouvelle règle</p>', 'do' => 'publish', 'applies_on' => today()->addDays(15)->toDateString()] + $text;
    admin('POST', "/$page/update", $new, $boss);
    $fresh();
    [, $html] = $web('GET', '/terms?lang=en');
    check('the new text says from when it applies', str_contains($html, 'The new rule') && str_contains($html, 'This text applies from') && str_contains($html, 'before=1'));
    [, $html] = $web('GET', '/terms?before=1&lang=en');
    check('and the one that still applies can be read', str_contains($html, 'price to fill in') && !str_contains($html, 'The new rule'));
    [, $b] = api('GET', '/api/customer/configuration');
    check('the app says it too, without the old text', str_contains($b['terms_and_conditions']['long_description'], 'This text applies from') && !isset($b['terms_and_conditions']['previous']));
    check('people who agreed are not asked again', !Consents::stillToAsk($yes->id));

    // 9. Closing an account on the website.
    AccountClosing::saveSettings('erase', 14);
    $fresh();
    $who = person('Tabe');
    [$code, $html] = $web('GET', '/delete-account?lang=en');
    check('the page opens without signing in', $code === 200 && str_contains($html, 'After 14 days we erase it'), $code);
    [, $html] = $web('GET', '/delete-account?lang=fr');
    check('in French', str_contains($html, 'Fermer votre compte') && str_contains($html, 'Après 14 jours'));
    $go = function (array $data, string $uri = '/delete-account/check') use ($web, &$session) {
        [, , $r, $request] = $web('POST', $uri, $data);
        $session = $request->session()->getId();
        return [$r, $request];
    };
    [, $request] = $go(['phone' => $who->phone, 'password' => 'wrong-password', 'type' => 'customer']);
    check('a wrong password closes nothing', $request->session()->get('closing_account') === null && User::find($who->id));
    [, $request] = $go(['phone' => $who->phone, 'password' => 'first-password', 'type' => 'driver']);
    check('nor does the wrong kind of account', $request->session()->get('closing_account') === null);
    [$r] = $go(['sure' => '1'], '/delete-account');
    check('nothing without the password', User::find($who->id) !== null);
    [, $request] = $go(['phone' => substr($who->phone, 4), 'password' => 'first-password', 'type' => 'customer']);
    check('the right one, typed the way people do', ($request->session()->get('closing_account')['id'] ?? null) === $who->id, $request->session()->all());
    // The next request of the same visitor.
    $step = function (string $method, string $uri, array $data, array $kept) {
        app('auth')->forgetGuards();
        app()->setLocale('en');
        $r = Request::create($uri, $method, $data, [], [], ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $store = app('session')->driver();
        $store->flush();
        $store->put($kept);
        $r->setLaravelSession($store);
        $c = app(\App\Http\Controllers\LegalPageController::class);
        $answer = $method === 'GET' ? $c->showClose($r) : $c->close($r, app(AccountClosing::class));
        return [$answer->getStatusCode(), (string)$answer->getContent(), $store];
    };
    $kept = ['closing_account' => ['id' => $who->id, 'until' => now()->addMinutes(5)->timestamp], 'site_lang' => 'en'];
    [, $html] = $step('GET', '/delete-account', [], $kept);
    check('it says whose account it is and asks', str_contains($html, 'Tabe') && str_contains($html, 'Yes, close my account'));
    $step('POST', '/delete-account', ['sure' => '0'], $kept);
    check('no: kept', User::find($who->id) !== null);
    $step('POST', '/delete-account', ['sure' => '1'], ['closing_account' => ['id' => $who->id, 'until' => now()->subMinute()->timestamp]] + $kept);
    check('too late: asked again', User::find($who->id) !== null);
    [, $html] = $step('POST', '/delete-account', ['sure' => '1'], $kept);
    $closure = AccountClosure::where('user_id', $who->id)->first();
    check('yes: closed, with the day it is erased', User::find($who->id) === null && $closure->source === 'web' && $closure->status === 'waiting' && str_contains($html, 'Your account is closed') && str_contains($html, now()->addDays(14)->isoFormat('D MMMM YYYY')));

    // 10. The pages find each other.
    [$code, $html] = $web('GET', '/');
    check('the home page leads there', $code === 200 && str_contains($html, '/delete-account'), $code);
    foreach (['/contact-us', '/about-us', '/privacy', '/refund-policy'] as $uri) {
        [$code] = $web('GET', $uri);
        check("$uri opens", $code === 200, $code);
    }
});
