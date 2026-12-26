<?php
/*
 * A shop's own website selling to another city: the cities and prices at checkout, the order, the
 * parcel (sent, received, never came). With LOOK=folder the pages are saved there. Rolled back.
 * Run from anywhere: php tests/MarketSite/other_city_site_test.php
 */
putenv('CACHE_DRIVER=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'broadcasting.default' => 'null', 'session.driver' => 'array', 'queue.default' => 'sync']);
$app['env'] = 'testing'; // no CSRF token needed for the posts

use App\Lib\PartnerAddresses;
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

use Modules\MarketManagement\Entities\MarketShopSend;
use Modules\ZoneManagement\Entities\City;

function look(string $name, string $html): string
{
    if ($dir = getenv('LOOK')) {
        file_put_contents("$dir/$name.html", preg_replace('/<head>/', '<head><base href="http://localhost/e-ride/">', $html, 1));
    }
    return $html;
}

DB::beginTransaction();
try {
    setting('partner_address_base', PartnerAddresses::TYPE, 'eride.test');
    foreach (['enabled' => '1', 'far_enabled' => '1', 'far_who' => 'verified', 'far_max_total' => '0', 'before_pay_verified_only' => '1'] as $k => $v) {
        setting('market_' . $k, MarketSettings::TYPE, $v);
    }
    \Modules\ZoneManagement\Lib\CityList::seed();
    $douala = (int)City::where('slug', 'douala')->value('id');
    $bamenda = (int)City::where('slug', 'bamenda')->value('id');
    $yaounde = (int)City::where('slug', 'yaounde')->value('id');
    $phone = '+2376' . random_int(10000000, 99999999);
    $seller = User::create(['first_name' => 'Seller', 'last_name' => 'Test', 'phone' => $phone, 'user_type' => CUSTOMER, 'is_active' => 1,
        'password' => bcrypt('secret-pass-1'), 'logged_in_via' => 'manual'])->fresh();
    $slug = 'site-far-' . Str::lower(Str::random(5));
    $shop = MarketShop::create(['user_id' => $seller->id, 'kind' => MarketShop::KIND_SHOP, 'name' => 'Douala Mode', 'slug' => $slug, 'status' => MarketShop::LIVE,
        'taking_orders' => true, 'fulfilment' => ['pickup'], 'pay_methods' => ['momo_delivery', 'pickup'], 'pickup_lat' => 4.048, 'pickup_lng' => 9.70, 'verified_at' => now()])->fresh();
    check('the shop is in Douala', $douala > 0 && (int)$shop->city_id === $douala, $shop->city_id);
    $shop->update(['sends_far' => true, 'far_pay' => 'both']);
    MarketShopSend::create(['shop_id' => $shop->id, 'city_id' => $bamenda, 'way' => 'bus', 'agency' => 'Vatican Express', 'price' => 2000, 'collect' => false, 'days' => 2]);
    MarketShopSend::create(['shop_id' => $shop->id, 'city_id' => $yaounde, 'way' => 'bus', 'agency' => null, 'price' => 3000, 'collect' => true, 'days' => 1]);
    $item = fn(array $set) => MarketItem::create($set + ['shop_id' => $shop->id, 'code' => Str::lower(Str::random(8)), 'condition' => 'new',
        'status' => MarketItem::LIVE, 'quantity' => 5, 'pickup' => true, 'category' => 'fashion', 'price' => 10000]);
    $bag = $item(['title' => 'Leather handbag']);
    $sofa = $item(['title' => 'Leather sofa', 'far' => false]);
    MarketSite::addressOf($shop);
    $site = 'http://' . $slug . '.eride.test';
    $fr = ['Accept-Language' => 'fr-FR,fr;q=0.9'];

    check('the item page says where it sends', str_contains(look('site_item', body(hit('GET', $site . '/i/' . $bag->code))), 'Bamenda'));
    check('the sofa does not', !str_contains(body(hit('GET', $site . '/i/' . $sofa->code)), 'Bamenda'));
    check('the shop page lists the cities', str_contains(look('site_about', body(hit('GET', $site . '/about'))), 'Bamenda'));

    $buyerPhone = '6' . random_int(50000000, 99999999);
    hit('POST', $site . '/cart/add', ['item' => $bag->code, 'qty' => 1]);
    hit('POST', $site . '/register', ['name' => 'Far Buyer', 'phone' => $buyerPhone, 'password' => 'buyer-pass-1', 'next' => '/checkout']);
    $buyer = User::where('phone', '+237' . $buyerPhone)->first();
    $buyer->forceFill(['city_id' => $bamenda])->save();
    $b = look('site_checkout', body(hit('GET', $site . '/checkout')));
    check('checkout: both cities with price and days', str_contains($b, 'value="' . $bamenda . '"') && str_contains($b, 'value="' . $yaounde . '"') && str_contains($b, getCurrencyFormat(2000))
        && str_contains($b, 'E-Ride does not hold the money'));
    look('site_checkout_fr', body(hit('GET', $site . '/checkout', [], $fr)));
    hit('POST', $site . '/checkout', ['fulfilment' => 'send', 'send_pay' => 'before']);
    check('no city: refused', MarketOrder::where('buyer_id', $buyer->id)->doesntExist());
    hit('POST', $site . '/checkout', ['fulfilment' => 'send', 'send_pay' => 'before', 'city' => (int)City::where('slug', 'garoua')->value('id')]);
    check('a city it does not send to: refused', MarketOrder::where('buyer_id', $buyer->id)->doesntExist());
    $r = hit('POST', $site . '/checkout', ['fulfilment' => 'send', 'send_pay' => 'before', 'city' => $bamenda, 'send_address' => 'Commercial Avenue']);
    $order = MarketOrder::with('lines')->where('buyer_id', $buyer->id)->first();
    check('ordered: 12,000 with sending', $order && $order->isSent() && $order->payable() === 12000.0 && $order->drop_address === 'Commercial Avenue', [$order?->toArray(), location($r)]);
    $page = $site . '/orders/' . $order->code;
    check('waiting for the shop', str_contains(look('site_order_new', body(hit('GET', $page))), getCurrencyFormat(12000)));

    $service = app(MarketOrderService::class);
    $service->respond($seller, $order->fresh('lines'), [$order->lines->first()->id => ['qty' => 1]]);
    $b = look('site_order_confirmed', body(hit('GET', $page)));
    check('confirmed: no receive code', !str_contains($b, (string)$order->fresh()->receive_code));
    hit('POST', $page . '/received');
    check('not received before it is sent', $order->fresh()->status === MarketOrder::CONFIRMED, $order->fresh()->status);
    $service->sent($seller, $order->fresh('lines'), 'Vatican Express', 'GX-4471');
    $b = look('site_order_sent', body(hit('GET', $page)));
    check('sent: agency and parcel number, and "I have the parcel"', str_contains($b, 'GX-4471') && str_contains($b, 'Vatican Express') && str_contains($b, '/received'));
    look('site_order_sent_fr', body(hit('GET', $page, [], $fr)));
    \Carbon\Carbon::setTestNow(now()->addDays(4)->setTime(10, 0));
    hit('POST', $page . '/missing', ['note' => 'Nothing at the agency']);
    $b = look('site_order_missing', body(hit('GET', $page)));
    check('it did not arrive: said', $order->fresh()->missing_at !== null && str_contains($b, 'E-Ride is checking'));
    hit('POST', $page . '/received');
    check('found: complete', $order->fresh()->status === 'completed', $order->fresh()->status);
    \Carbon\Carbon::setTestNow();
    check('no seller phone anywhere', !str_contains(body(hit('GET', $page)), substr($phone, 4)));
} catch (Throwable $e) {
    check("no exception", false, $e->getMessage() . " @ " . $e->getFile() . ":" . $e->getLine()); echo $e->getTraceAsString(), "\n";
} finally {
    DB::rollBack();
    Cache::flush();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
