<?php
/*
 * Own domains for Market shops (App\Lib\CustomDomains): rules for names, who may have one, the fee
 * and its payment hook, the DNS check, the list for the server script, and real requests on the
 * domain, on www, and on the free address (moving to the domain only while it works).
 * Run from anywhere: php tests/MarketSite/custom_domain_test.php
 */
putenv('CACHE_DRIVER=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'broadcasting.default' => 'null', 'session.driver' => 'array', 'queue.default' => 'sync']);
$app['env'] = 'testing'; // no CSRF token needed for the posts

use App\Lib\CustomDomains;
use App\Lib\PartnerAddresses;
use App\Models\PartnerAddress;
use Modules\Gateways\Entities\PaymentRequest;
use Modules\MarketManagement\Http\Controllers\Api\MarketWebsiteController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\MarketManagement\Entities\MarketConversation;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketMessage;
use Modules\MarketManagement\Entities\MarketOrder;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\MarketSettings;
use Modules\MarketManagement\Lib\MarketSite;
use Modules\MarketManagement\Service\MarketChatService;
use Modules\MarketManagement\Service\MarketOrderService;
use Modules\UserManagement\Entities\User;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ']' : '') . "\n";
}

/** The browser's cookies, per host. */
$jar = [];

/** One request through the kernel, with this host's cookies; keeps the cookies it sets. */
function hit(string $method, string $url, array $data = [], array $headers = [])
{
    global $app, $jar;
    auth()->forgetGuards();
    view()->share('hostPartner', null);
    $host = parse_url($url, PHP_URL_HOST);
    $server = [];
    foreach ($headers as $k => $v) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $k))] = $v;
    }
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $request = Request::create($url, $method, $data, $jar[$host] ?? [], [], $server);
    $response = $kernel->handle($request);
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->isCleared()) {
            unset($jar[$host][$cookie->getName()]);
        } else {
            $jar[$host][$cookie->getName()] = $cookie->getValue();
        }
    }
    $kernel->terminate($request, $response);
    return $response;
}

function body($r): string
{
    return (string)$r->getContent();
}

function location($r): string
{
    return (string)$r->headers->get('Location');
}

function setting(string $key, string $type, string $value): void
{
    updateBusinessSetting(keyName: $key, settingType: $type, value: $value);
    Cache::flush();
    \App\Lib\BusinessSettingCache::flush();
}


/** The owner's website API, called as the app would (signed in as $user). */
function api(string $action, $user, array $data = []): array
{
    $request = Request::create('/api/customer/market/shop/website', $action === 'show' ? 'GET' : 'POST', $data);
    app()->instance('request', $request); // (rebinding resets the user resolver: set it after)
    $request->setUserResolver(fn() => $user);
    $response = app(MarketWebsiteController::class)->{$action}($request);
    return ['status' => $response->getStatusCode()] + (array)json_decode($response->getContent(), true);
}

$coveredFile = storage_path('app/custom_domains_covered.txt');
$coveredBefore = is_file($coveredFile) ? file_get_contents($coveredFile) : null;
$ip = '203.0.113.5';
$dns = [];
CustomDomains::$resolver = function (string $host) use (&$dns) { return $dns[$host] ?? []; };

DB::beginTransaction();
try {
    setting('partner_address_base', PartnerAddresses::TYPE, 'eride.test');
    setting('market_enabled', MarketSettings::TYPE, '1');
    setting('custom_domain_status', CustomDomains::TYPE, '1');
    setting('custom_domain_fee', CustomDomains::TYPE, '10000');
    setting('custom_domain_months', CustomDomains::TYPE, '12');
    $keepIp = fn() => Cache::put('custom_domains:server_ip', $ip, 3600);
    $keepIp();
    @unlink($coveredFile);

    $mk = fn(string $first) => User::create([
        'first_name' => $first, 'last_name' => 'Test', 'phone' => '+2376' . random_int(10000000, 99999999), 'user_type' => CUSTOMER, 'is_active' => 1,
        'password' => bcrypt('secret-pass-1'), 'logged_in_via' => 'manual',
    ])->fresh();
    $seller = $mk('Seller');
    $slug = 'dom-test-' . Str::lower(Str::random(5));
    $shop = MarketShop::create([
        'user_id' => $seller->id, 'kind' => MarketShop::KIND_SHOP, 'name' => 'Domain Test Fabrics', 'slug' => $slug, 'status' => MarketShop::LIVE,
        'about' => 'Wax in Bamenda.', 'taking_orders' => true, 'fulfilment' => ['pickup'], 'pay_methods' => ['pickup'], 'map_visible' => false,
        'verified_at' => now(),
    ]);
    MarketItem::create(['shop_id' => $shop->id, 'code' => Str::lower(Str::random(8)), 'title' => 'Blue wax', 'price' => 8000, 'condition' => 'new',
        'status' => MarketItem::LIVE, 'quantity' => 4, 'pickup' => true, 'category' => 'fashion']);
    $other = $mk('Other');
    $otherShop = MarketShop::create(['user_id' => $other->id, 'kind' => MarketShop::KIND_SHOP, 'name' => 'Unverified Shop',
        'slug' => 'dom-other-' . Str::lower(Str::random(5)), 'status' => MarketShop::LIVE]);
    $free = 'https://' . $slug . '.eride.test';
    $domain = 'mamafons-test.cm';

    // ---- names ---------------------------------------------------------------------------
    check('clean: scheme, www, case and path go', CustomDomains::clean(' https://www.MamaFons-Test.cm/menu ') === $domain);
    check('clean: an IP is not a domain', CustomDomains::clean('203.0.113.5') === '');
    check("E-Ride's own names are refused", CustomDomains::problem('innovakickstarter.com') !== null
        && CustomDomains::problem('posinnova.innovakickstarter.com') !== null && CustomDomains::problem('eride.innovakickstarter.com') !== null);
    check('a deeper name under the partner addresses is allowed', CustomDomains::problem('shop.' . substr($slug, 0, 12) . '.eride.test') === null);
    check('a bought domain is fine', CustomDomains::problem($domain) === null);
    check('a domain too long for the server is refused', CustomDomains::problem(str_repeat('a', 40) . '.cm') !== null
        && CustomDomains::problem(str_repeat('a', 39) . '.cm') === null);

    // ---- who may have one ----------------------------------------------------------------
    $r = api('show', $seller);
    $own = $r['data']['own_domain'] ?? [];
    check('owner: website info, allowed, no domain yet', $r['status'] === 200 && ($own['allowed'] ?? null) === true && ($own['status'] ?? '') === 'none'
        && ($own['server_ip'] ?? '') === $ip && ($own['fee'] ?? 0) === 10000 && ($own['months'] ?? 0) === 12, $r);
    $r = api('domain', $other, ['domain' => 'other-test.cm']);
    check('unverified shop: refused with the reason', $r['status'] === 403 && ($r['errors'][0]['error_code'] ?? '') === 'domain_not_allowed'
        && str_contains($r['errors'][0]['message'] ?? '', 'Verified'), $r);
    $r = api('show', $other);
    check('unverified shop sees why', str_contains((string)($r['data']['own_domain']['not_allowed_reason'] ?? ''), 'Verified'), $r);
    check('someone without a shop: refused', api('show', $mk('Nobody'))['status'] === 403);

    // ---- setting it ----------------------------------------------------------------------
    $r = api('domain', $seller, ['domain' => 'https://www.MamaFons-Test.cm/']);
    check('domain saved, cleaned, waiting for payment', $r['status'] === 200 && ($r['data']['own_domain']['domain'] ?? '') === $domain
        && ($r['data']['own_domain']['status'] ?? '') === 'pay', $r);
    $address = PartnerAddress::where('kind', 'market')->where('owner_id', $shop->id)->first();
    check('website stays on the free address meanwhile', ($r['data']['website'] ?? '') === $free . '/', $r['data']['website'] ?? null);
    $otherShop->update(['verified_at' => now()]);
    $r = api('domain', $other, ['domain' => $domain]);
    check('a domain another shop uses is refused', $r['status'] === 403 && str_contains($r['errors'][0]['message'] ?? '', 'Another shop'), $r);
    $r = api('domain', $seller, ['domain' => 'eride.innovakickstarter.com']);
    check("E-Ride's domain refused through the API too", $r['status'] === 403, $r);
    check('the old domain stays after a refused change', $address->fresh()->custom_domain === $domain);

    // ---- paying --------------------------------------------------------------------------
    $pay = fn(float $amount, int $id) => CustomDomains::onGatewayPaid((new PaymentRequest())->forceFill([
        'id' => (string)$id, 'is_paid' => 1, 'attribute' => CustomDomains::ATTRIBUTE, 'attribute_id' => (string)$address->id, 'payment_amount' => $amount]));
    $pay(5000, 900001);
    check('too little money: nothing paid', $address->fresh()->domain_paid_until === null);
    $pay(10000, 900002);
    $until = $address->fresh()->domain_paid_until;
    check('paid: 12 months from today', $until && abs($until->diffInDays(now()->addMonths(12))) < 2, (string)$until);
    $pay(10000, 900002);
    check('the same payment twice counts once', $address->fresh()->domain_paid_until->equalTo($until));
    $pay(10000, 900003);
    check('a second payment adds 12 months to the end', abs($address->fresh()->domain_paid_until->diffInDays($until->copy()->addMonths(12))) < 2);
    $r = api('show', $seller);
    check('paid, not pointing here: status dns', ($r['data']['own_domain']['status'] ?? '') === 'dns', $r['data']['own_domain'] ?? null);

    // ---- DNS and the server's list -------------------------------------------------------
    $dns[$domain] = ['198.51.100.9'];
    $r = api('check', $seller);
    check('pointing elsewhere: still dns', ($r['data']['own_domain']['status'] ?? '') === 'dns');
    $dns[$domain] = [$ip];
    $r = api('check', $seller);
    check('pointing here: certificate on its way', ($r['data']['own_domain']['status'] ?? '') === 'certificate', $r['data']['own_domain'] ?? null);
    \Illuminate\Support\Facades\Artisan::call('partner-addresses:domains');
    $out = trim(\Illuminate\Support\Facades\Artisan::output());
    check('server list: domain, no www, free address', $out === $domain . ' 0 ' . $slug . '.eride.test', $out);
    $dns['www.' . $domain] = [$ip];
    \Illuminate\Support\Facades\Artisan::call('partner-addresses:domains');
    check('server list: www once it points here', trim(\Illuminate\Support\Facades\Artisan::output()) === $domain . ' 1 ' . $slug . '.eride.test');
    $otherAddress = PartnerAddresses::for('market', $otherShop);
    $otherAddress->update(['custom_domain' => 'unpaid-test.cm']);
    $dns['unpaid-test.cm'] = [$ip];
    \Illuminate\Support\Facades\Artisan::call('partner-addresses:domains');
    check('server list leaves out an unpaid domain', !str_contains(\Illuminate\Support\Facades\Artisan::output(), 'unpaid-test.cm'));

    $dns[$domain] = [];
    check('a lookup with no answer keeps a domain that worked', CustomDomains::checkDns($address->fresh()) && $address->fresh()->domain_dns_ok_at !== null);
    $dns[$domain] = [$ip];

    // Before the certificate: the domain sends visitors to the free address, the free address serves the site.
    Cache::flush(); $keepIp();
    $r = hit('GET', 'https://' . $domain . '/about');
    check('no certificate yet: domain goes to the free address', $r->isRedirect() && location($r) === $free . '/about', location($r));
    $r = hit('GET', $free . '/about');
    check('free address serves the site meanwhile', $r->getStatusCode() === 200 && str_contains(body($r), 'Domain Test Fabrics'), $r->getStatusCode());

    // The script wrote its list: the domain works.
    file_put_contents($coveredFile, $domain . "\n");
    Cache::flush(); $keepIp();
    $r = api('show', $seller);
    check('active: website is the domain', ($r['data']['own_domain']['status'] ?? '') === 'active' && ($r['data']['website'] ?? '') === 'https://' . $domain . '/'
        && ($r['data']['own_domain']['url'] ?? '') === 'https://' . $domain . '/', $r['data'] ?? null);
    check("the app's shop card knows the domain works", (\Modules\MarketManagement\Transformers\MarketPresenter::shop($shop->fresh(), $seller->id, true)['website_domain'] ?? '') === 'active');
    check("the app's shop card gets the domain", (\Modules\MarketManagement\Transformers\MarketPresenter::shop($shop->fresh(), $seller->id, true)['website'] ?? '') === 'https://' . $domain . '/');
    $r = hit('GET', 'https://' . $domain . '/');
    $b = body($r);
    check('domain serves the shop', $r->getStatusCode() === 200 && str_contains($b, 'Domain Test Fabrics') && str_contains($b, 'Blue wax'), $r->getStatusCode());
    check('links on the domain stay on the domain', str_contains($b, 'https://' . $domain . '/about') && !str_contains($b, $slug . '.eride.test/about'));
    $r = hit('GET', 'https://' . $domain . '/sitemap.xml');
    check('sitemap lists the domain', $r->getStatusCode() === 200 && str_contains(body($r), '<loc>https://' . $domain . '/'));
    $r = hit('GET', 'https://www.' . $domain . '/about?x=1');
    check('www goes to the domain for good (301)', $r->getStatusCode() === 301 && location($r) === 'https://' . $domain . '/about?x=1', [$r->getStatusCode(), location($r)]);
    $r = hit('GET', $free . '/about?x=1');
    check('free address moves visitors to the domain', $r->getStatusCode() === 302 && location($r) === 'https://' . $domain . '/about?x=1', location($r));
    $r = hit('GET', $free . '/.well-known/acme-challenge/abc');
    check('certificate checks on the free address are not moved', !str_contains(location($r), $domain), location($r));
    $r = hit('POST', $free . '/signin', ['phone' => '670000000', 'password' => 'x']);
    check('a form sent on the free address is not moved', !str_contains(location($r), $domain), location($r));
    $r = hit('GET', 'https://' . $domain . '/signin');
    check('sign-in page on the domain', $r->getStatusCode() === 200 && str_contains(body($r), 'password'));
    $r = hit('GET', 'https://' . $domain . '/_site');
    check('inner path on the domain is the same page', $r->getStatusCode() === 200 || $r->isRedirect());

    // Unknown and E-Ride hosts are untouched.
    $r = hit('GET', 'https://not-a-shop-test.cm/');
    check('a domain nobody has is not a shop', !str_contains(body($r), 'Domain Test Fabrics'));

    // ---- stops working -------------------------------------------------------------------
    $address->update(['domain_paid_until' => now()->subDay()]);
    Cache::flush(); $keepIp();
    $r = hit('GET', 'https://' . $domain . '/about');
    check('payment ran out: domain goes to the free address', $r->isRedirect() && location($r) === $free . '/about', location($r));
    $r = hit('GET', $free . '/about');
    check('payment ran out: free address serves the site again', $r->getStatusCode() === 200);
    check('payment ran out: status pay', CustomDomains::status($address->fresh()) === 'pay');

    $address->update(['domain_free' => true]);
    Cache::flush(); $keepIp();
    check('given free by E-Ride: active without paying', CustomDomains::status($address->fresh()) === 'active');
    $r = api('show', $seller);
    check('given free: nothing to pay shown', ($r['data']['own_domain']['fee'] ?? 1) === 0 && ($r['data']['own_domain']['free'] ?? false) === true);
    try {
        app(CustomDomains::class)->payLink($address->fresh(), $seller, $free);
        check('given free: no payment link', false);
    } catch (\Illuminate\Validation\ValidationException) {
        check('given free: no payment link', true);
    }

    $shop->update(['verified_at' => null]);
    Cache::flush(); $keepIp();
    $r = hit('GET', 'https://' . $domain . '/');
    check('no longer verified: domain goes to the free address', $r->isRedirect() && location($r) === $free . '/', location($r));
    check('no longer verified: status not_allowed', CustomDomains::status($address->fresh()) === 'not_allowed');
    $shop->update(['verified_at' => now()]);

    setting('custom_domain_status', CustomDomains::TYPE, '0');
    $keepIp();
    \Illuminate\Support\Facades\Artisan::call('partner-addresses:domains');
    check('feature off: server list empty', trim(\Illuminate\Support\Facades\Artisan::output()) === '');
    check('feature off: domain not active', !CustomDomains::active($address->fresh()));
    check('feature off: the shop card shows no domain section', \Modules\MarketManagement\Transformers\MarketPresenter::shop($shop->fresh(), $seller->id, true)['website_domain'] === null);
    setting('custom_domain_status', CustomDomains::TYPE, '1');
    $keepIp();

    // ---- removing ------------------------------------------------------------------------
    $r = api('domain', $seller, ['domain' => '']);
    check('owner removes the domain', $r['status'] === 200 && array_key_exists('domain', $r['data']['own_domain'] ?? []) && $r['data']['own_domain']['domain'] === null
        && ($r['data']['website'] ?? '') === $free . '/', $r['data'] ?? null);
    check('the time paid for stays', $address->fresh()->domain_free === true || $address->fresh()->domain_paid_until !== null);
    Cache::flush(); $keepIp();
    $r = hit('GET', 'https://' . $domain . '/');
    check('removed domain opens nothing of the shop', !str_contains(body($r), 'Domain Test Fabrics') && !str_contains(location($r), $slug));
} catch (Throwable $e) {
    check("no exception", false, $e->getMessage() . " @ " . $e->getFile() . ":" . $e->getLine()); echo $e->getTraceAsString(), "\n";
} finally {
    DB::rollBack();
    Cache::flush();
    if ($coveredBefore === null) {
        @unlink($coveredFile);
    } else {
        file_put_contents($coveredFile, $coveredBefore);
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
