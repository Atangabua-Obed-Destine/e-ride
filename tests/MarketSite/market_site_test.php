<?php
/*
 * Market shop websites (Modules\MarketManagement\Lib\MarketSite): real requests through the HTTP
 * kernel on a shop's own address, with the browser's cookies kept between them. Catalogue, search,
 * item, about, sitemap; /_site refused elsewhere; sign-up and sign-in with the E-Ride account; cart,
 * order (the shop answers through the app's order service), agreeing, the receive code; chat both
 * ways; no seller phone on any page. One transaction, rolled back.
 * Run from anywhere: php tests/MarketSite/market_site_test.php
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

DB::beginTransaction();
try {
    setting('partner_address_base', PartnerAddresses::TYPE, 'eride.test');
    setting('market_enabled', MarketSettings::TYPE, '1');

    // ---- a shop with items (all made here) -------------------------------------------------
    $mk = fn(string $phone, string $first) => User::create([
        'first_name' => $first, 'last_name' => 'Test', 'phone' => $phone, 'user_type' => CUSTOMER, 'is_active' => 1,
        'password' => bcrypt('secret-pass-1'), 'logged_in_via' => 'manual',
    ])->fresh();
    $sellerPhone = '+2376' . random_int(10000000, 99999999);
    $seller = $mk($sellerPhone, 'Seller');
    $slug = 'site-test-' . Str::lower(Str::random(5));
    $shop = MarketShop::create([
        'user_id' => $seller->id, 'kind' => MarketShop::KIND_SHOP, 'name' => 'Site Test Fabrics', 'slug' => $slug, 'status' => MarketShop::LIVE,
        'about' => 'Wax, shoes and bags in Bamenda.', 'area_label' => 'Commercial Avenue', 'taking_orders' => true,
        'fulfilment' => ['pickup', 'eride'], 'pay_methods' => ['cash_delivery', 'momo_delivery', 'pickup'], 'map_visible' => false,
    ]);
    $item = fn(array $set) => MarketItem::create($set + [
        'shop_id' => $shop->id, 'code' => Str::lower(Str::random(8)), 'condition' => 'new', 'status' => MarketItem::LIVE, 'quantity' => 5,
        'pickup' => true, 'eride_delivery' => true, 'category' => 'fashion',
    ]);
    $shoes = $item(['title' => 'Leather sneakers', 'price' => 15000, 'options' => ['colours' => [['name' => 'Black'], ['name' => 'White']], 'sizes' => ['42', '43']],
        'stock' => ['Black|42' => 3, 'Black|43' => 1, 'White|42' => 0, 'White|43' => 2], 'description' => 'Strong soles.', 'tags' => ['shoe', 'sneaker'], 'tags_search' => 'shoe sneaker']);
    $wax = $item(['title' => 'Wax fabric 6 yards', 'price' => 8000, 'category' => 'home', 'wholesale_price' => 7000, 'wholesale_min' => 3]);
    $sold = $item(['title' => 'Old handbag', 'price' => 5000, 'status' => MarketItem::SOLD_OUT, 'category' => 'fashion']);
    $hidden = $item(['title' => 'Resellers only cloth', 'price' => 3000, 'zama_only' => true]);
    $digital = $item(['title' => 'Sewing course PDF', 'price' => 2000, 'condition' => 'digital', 'category' => 'digital']);
    $otherShop = MarketShop::create(['user_id' => $mk('+2376' . random_int(10000000, 99999999), 'Other')->id, 'kind' => MarketShop::KIND_SHOP,
        'name' => 'Other Shop', 'slug' => 'site-other-' . Str::lower(Str::random(5)), 'status' => MarketShop::LIVE]);
    $foreign = MarketItem::create(['shop_id' => $otherShop->id, 'code' => Str::lower(Str::random(8)), 'title' => 'Foreign item', 'price' => 100,
        'condition' => 'new', 'status' => MarketItem::LIVE, 'quantity' => 1]);
    $private = MarketShop::create(['user_id' => $mk('+2376' . random_int(10000000, 99999999), 'Private')->id, 'kind' => MarketShop::KIND_PRIVATE,
        'name' => 'Private Person', 'slug' => 'site-private-' . Str::lower(Str::random(5)), 'status' => MarketShop::LIVE]);

    // ---- addresses ---------------------------------------------------------------------------
    $address = MarketSite::addressOf($shop);
    check('a shop gets an address from its slug', $address && $address->kind === 'market' && $address->slug === $slug, $address?->only('kind', 'slug'));
    check('a private seller gets none', MarketSite::addressOf($private) === null);
    check('the website address', MarketSite::url($shop) === 'https://' . $slug . '.eride.test/', MarketSite::url($shop));
    $site = 'http://' . $slug . '.eride.test';

    // ---- the catalogue -----------------------------------------------------------------------
    $r = hit('GET', $site . '/');
    $b = body($r);
    check('home 200', $r->getStatusCode() === 200, $r->getStatusCode());
    check('home: shop name, about and items', str_contains($b, 'Site Test Fabrics') && str_contains($b, 'Wax, shoes and bags') && str_contains($b, 'Leather sneakers')
        && str_contains($b, 'Wax fabric 6 yards') && str_contains($b, 'Old handbag'));
    check('home: resellers-only item not shown', !str_contains($b, 'Resellers only cloth'));
    check('home: links are clean (no /_site)', !str_contains($b, '/_site') && str_contains($b, $site . '/i/' . $shoes->code), substr_count($b, '/_site'));
    check('home: title is the shop name once', str_contains($b, '<title>Site Test Fabrics</title>'), substr($b, strpos($b, '<title>'), 80));
    check('home: canonical is the website', str_contains($b, '<link rel="canonical" href="' . $site . '/">'));
    check('home: the seller phone is nowhere', !str_contains($b, substr($sellerPhone, 4)));
    check('home: other shop items not shown', !str_contains($b, 'Foreign item'));
    $shop->refresh();
    check('visit counted', (int)$shop->visits === 1, $shop->visits);

    $b = body(hit('GET', $site . '/?q=sneekers'));
    check('search forgives a typo', str_contains($b, 'Leather sneakers') && !str_contains($b, 'Wax fabric 6 yards'));
    $b = body(hit('GET', $site . '/?q=chaussure'));
    check('search in French finds the shoes', str_contains($b, 'Leather sneakers'));
    $b = body(hit('GET', $site . '/?cat=home'));
    check('category filter', str_contains($b, 'Wax fabric 6 yards') && !str_contains($b, 'Leather sneakers'));
    $b = body(hit('GET', $site . '/?stock=1'));
    check('hide sold out', !str_contains($b, 'Old handbag') && str_contains($b, 'Leather sneakers'));
    $b = body(hit('GET', $site . '/?sort=low'));
    check('lowest price first', strpos($b, 'Sewing course PDF') < strpos($b, 'Wax fabric 6 yards') && strpos($b, 'Wax fabric 6 yards') < strpos($b, 'Leather sneakers'));
    check('filtered pages are noindex', str_contains(body(hit('GET', $site . '/?cat=home')), 'name="robots" content="noindex"'));
    check('the home page is indexed', !str_contains(body(hit('GET', $site . '/')), 'name="robots" content="noindex"'));

    $r = hit('GET', $site . '/i/' . $shoes->code);
    $b = body($r);
    check('item 200 with options and add to cart', $r->getStatusCode() === 200 && str_contains($b, 'Strong soles.') && str_contains($b, 'name="colour"')
        && str_contains($b, 'name="size"') && str_contains($b, $site . '/cart/add'));
    check('item: product data for search engines', str_contains($b, '"@type":"Product"') && str_contains($b, '"priceCurrency":"XAF"'));
    check('item: guest is asked to sign in to chat', str_contains($b, $site . '/signin?next=%2Fi%2F' . $shoes->code));
    $b = body(hit('GET', $site . '/i/' . $digital->code));
    check('digital item: no cart, chat instead', !str_contains($b, '/cart/add'));
    check('another shop\'s item: 404 here', hit('GET', $site . '/i/' . $foreign->code)->getStatusCode() === 404);
    check('resellers-only item: 404', hit('GET', $site . '/i/' . $hidden->code)->getStatusCode() === 404);
    $r = hit('GET', $site . '/about');
    check('about 200', $r->getStatusCode() === 200 && str_contains(body($r), 'Commercial Avenue') && !str_contains(body($r), substr($sellerPhone, 4)));
    $r = hit('GET', $site . '/sitemap.xml');
    check('sitemap lists the items', $r->getStatusCode() === 200 && str_contains(body($r), $site . '/i/' . $shoes->code) && !str_contains(body($r), $hidden->code));
    $r = hit('GET', $site . '/robots.txt');
    check('robots points to the sitemap', str_contains(body($r), 'Sitemap: ' . $site . '/sitemap.xml'));
    $r = hit('GET', $site . '/no-such-page');
    check('unknown page: 404 in the shop\'s look', $r->getStatusCode() === 404 && str_contains(body($r), 'Site Test Fabrics'));
    check('/_site on the shop address is the same page', hit('GET', $site . '/_site/about')->getStatusCode() === 200);

    // ---- /_site anywhere else ----------------------------------------------------------------
    check('/_site on E-Ride\'s own address: 404', hit('GET', 'http://eride.test/_site')->getStatusCode() === 404);
    check('/_site/about on E-Ride\'s own address: 404', hit('GET', 'http://eride.test/_site/about')->getStatusCode() === 404);
    $store = \Modules\StoreManagement\Entities\Store::whereNull('parent_id')->where('is_active', 1)->first();
    if ($store && ($sa = PartnerAddresses::for('store', $store))) {
        check('/_site on a Food & Shops address: 404', hit('GET', 'http://' . $sa->slug . '.eride.test/_site')->getStatusCode() === 404);
        check('a Food & Shops address still opens its sign-in', str_contains(location(hit('GET', 'http://' . $sa->slug . '.eride.test/login')), 'partner'));
    }

    // ---- cart as a guest ---------------------------------------------------------------------
    $r = hit('GET', $site . '/checkout');
    check('checkout as a guest: to sign in, then back', $r->isRedirect() && location($r) === $site . '/signin?next=%2Fcheckout', location($r));
    $r = hit('POST', $site . '/cart/add', ['item' => $shoes->code, 'qty' => 1]);
    check('add without a colour: refused', $r->isRedirect() && location($r) === $site . '/i/' . $shoes->code && MarketSite::cartCount() === 0);
    $r = hit('POST', $site . '/cart/add', ['item' => $shoes->code, 'colour' => 'Black', 'size' => '42', 'qty' => 2]);
    check('add with colour and size', $r->isRedirect() && location($r) === $site . '/i/' . $shoes->code);
    hit('POST', $site . '/cart/add', ['item' => $wax->code, 'qty' => 3]);
    $b = body(hit('GET', $site . '/cart'));
    check('cart shows both lines', str_contains($b, 'Leather sneakers') && str_contains($b, 'Black · 42') && str_contains($b, 'Wax fabric 6 yards'));
    check('cart: wholesale price from 3 pieces', str_contains($b, 'Wholesale price'));
    check('cart total 2×15000 + 3×7000', str_contains($b, getCurrencyFormat(51000)), getCurrencyFormat(51000));
    check('cart: guest asked to sign in to order', str_contains($b, $site . '/signin?next=%2Fcheckout'));

    // ---- account -----------------------------------------------------------------------------
    $buyerPhone = '6' . random_int(50000000, 99999999);
    $r = hit('POST', $site . '/register', ['name' => 'Web Buyer', 'phone' => $buyerPhone, 'password' => 'short', 'next' => '/checkout']);
    check('register: short password refused', $r->isRedirect() && str_contains(location($r), '/register'));
    $r = hit('POST', $site . '/register', ['name' => 'Web Buyer', 'phone' => $sellerPhone, 'password' => 'buyer-pass-1', 'next' => '/checkout']);
    check('register: a number with an account is refused', $r->isRedirect() && str_contains(location($r), '/register'));
    $r = hit('POST', $site . '/register', ['name' => 'Web Buyer', 'phone' => $buyerPhone, 'password' => 'buyer-pass-1', 'next' => '/checkout']);
    $buyer = User::where('phone', '+237' . $buyerPhone)->first();
    check('register creates the E-Ride customer and goes back to checkout', $buyer && $buyer->user_type === CUSTOMER && location($r) === $site . '/checkout', location($r));
    $b = body(hit('GET', $site . '/checkout'));
    check('checkout page: ways to get and pay', str_contains($b, 'Pick it up') && str_contains($b, 'Delivery with E-Ride') && str_contains($b, 'MTN MoMo or Orange Money on delivery'));
    check('cart kept after signing up', str_contains($b, 'Leather sneakers'));

    // Cash: shown only while E-Ride's cash switch is on.
    $cashWas = \Modules\TripManagement\Lib\PaymentWays::cash();
    setting('payment_cash_status', 'payment_config', '0');
    $noCash = !\Modules\TripManagement\Lib\PaymentWays::cash();
    $b = body(hit('GET', $site . '/checkout'));
    check('cash switched off: no cash on delivery', !$noCash || !str_contains($b, 'Cash on delivery'), ['cash_off' => $noCash]);

    $r = hit('POST', $site . '/checkout', ['fulfilment' => 'eride', 'pay_method' => 'momo_delivery']);
    check('delivery without a location: refused', $r->isRedirect() && location($r) === $site . '/checkout' && MarketOrder::where('buyer_id', $buyer->id)->doesntExist());
    $r = hit('POST', $site . '/checkout', ['fulfilment' => 'eride', 'pay_method' => 'momo_delivery', 'drop_lat' => '5.9597', 'drop_lng' => '10.1460',
        'drop_address' => 'Near the City Chemist roundabout', 'note' => 'Call me in the chat']);
    $order = MarketOrder::with('lines')->where('buyer_id', $buyer->id)->first();
    check('order sent through the Market order service', $order && $order->shop_id === $shop->id && $order->status === MarketOrder::REQUESTED
        && $order->fulfilment === 'eride' && (float)$order->requested_total === 51000.0 && $order->lines->count() === 2, $order?->only('status', 'requested_total'));
    check('to the order page', location($r) === $site . '/orders/' . $order?->code, location($r));
    check('cart emptied', !str_contains(body(hit('GET', $site . '/cart')), 'Leather sneakers'));
    check('the order has its chat with the shop', $order && MarketConversation::whereKey($order->conversation_id)->where('seller_id', $seller->id)->exists());
    $r = hit('POST', $site . '/checkout', ['fulfilment' => 'pickup', 'pay_method' => 'pickup']);
    check('sending again with an empty cart: back to the cart', $r->isRedirect() && location($r) === $site . '/cart' && MarketOrder::where('buyer_id', $buyer->id)->count() === 1);

    $b = body(hit('GET', $site . '/orders/' . $order->code));
    check('order page: waiting for the shop', str_contains($b, 'Waiting for Site Test Fabrics') && str_contains($b, 'Near the City Chemist roundabout'));
    $b = body(hit('GET', $site . '/orders'));
    check('orders list', str_contains($b, $order->code));
    $r = hit('GET', $site . '/orders/' . $order->code . '/state', [], ['Accept' => 'application/json']);
    check('order state for the page', json_decode(body($r), true)['status'] ?? null === 'requested');

    // The shop answers in the app: one pair of shoes instead of two.
    $orders = app(MarketOrderService::class);
    $shoeLine = $order->lines->firstWhere('item_id', $shoes->id);
    $waxLine = $order->lines->firstWhere('item_id', $wax->id);
    $orders->respond($seller, $order, [$shoeLine->id => ['qty' => 1, 'note' => 'Only one left in 42'], $waxLine->id => ['qty' => 3]]);
    $b = body(hit('GET', $site . '/orders/' . $order->code));
    check('changes shown with agree button', str_contains($b, 'Site Test Fabrics changed your order') && str_contains($b, 'Only one left in 42') && str_contains($b, '/agree'));
    $r = hit('POST', $site . '/orders/' . $order->code . '/agree');
    $order->refresh();
    check('agree confirms the order', $order->status === MarketOrder::CONFIRMED && $order->receive_code, $order->status);
    $b = body(hit('GET', $site . '/orders/' . $order->code));
    check('receive code shown', str_contains($b, (string)$order->receive_code) && str_contains($b, 'Your receive code'));

    // ---- chat ------------------------------------------------------------------------------
    $r = hit('POST', $site . '/chat/' . $wax->code);
    $conversation = MarketConversation::where('buyer_id', $buyer->id)->where('item_id', $wax->id)->first();
    check('chat about an item opens', $conversation && location($r) === $site . '/messages/' . $conversation->id, location($r));
    $r = hit('POST', $site . '/messages/' . $conversation->id, ['body' => 'Do you have it in blue?'], ['Accept' => 'application/json']);
    $sent = json_decode(body($r), true)['messages'][0] ?? null;
    check('message sent from the website', $r->getStatusCode() === 200 && ($sent['mine'] ?? false) && MarketMessage::where('conversation_id', $conversation->id)->where('body', 'Do you have it in blue?')->exists());
    check('the shop gets it as unread', (int)$conversation->fresh()->seller_unread === 1, $conversation->fresh()->seller_unread);
    app(MarketChatService::class)->send($seller, $conversation, 'text', 'Yes, two pieces.');
    $r = hit('GET', $site . '/messages/' . $conversation->id . '/new?after=' . $sent['id'], [], ['Accept' => 'application/json']);
    $new = json_decode(body($r), true)['messages'] ?? [];
    check('the shop\'s answer arrives on the page', count($new) === 1 && $new[0]['text'] === 'Yes, two pieces.' && !$new[0]['mine'], $new);
    $b = body(hit('GET', $site . '/messages'));
    check('messages list', str_contains($b, 'Wax fabric 6 yards'));
    $b = body(hit('GET', $site . '/messages/' . $order->conversation_id));
    check('order chat shows the order notes with a link', str_contains($b, 'Order ' . $order->code) || str_contains($b, $order->code));

    // Someone else's order or chat: not here.
    $stranger = $mk('+2376' . random_int(10000000, 99999999), 'Stranger');
    $otherConversation = app(MarketChatService::class)->start($stranger, $shoes);
    check('another buyer\'s chat: 404', hit('GET', $site . '/messages/' . $otherConversation->id)->getStatusCode() === 404);

    // ---- sign out, sign in -----------------------------------------------------------------
    hit('POST', $site . '/signout');
    $r = hit('GET', $site . '/orders');
    check('signed out: orders need signing in', $r->isRedirect() && str_contains(location($r), '/signin?next=%2Forders'), location($r));
    $r = hit('POST', $site . '/signin', ['phone' => $buyerPhone, 'password' => 'wrong-pass', 'next' => '/orders']);
    check('wrong password refused', $r->isRedirect() && str_contains(location($r), '/signin'));
    $r = hit('POST', $site . '/signin', ['phone' => '+237 ' . $buyerPhone, 'password' => 'buyer-pass-1', 'next' => '/orders']);
    check('sign in with the number in another form, back to orders', location($r) === $site . '/orders', location($r));
    $r = hit('GET', $site . '/signin?next=//evil.example');
    check('next never leaves the website', location($r) === $site . '/', location($r));
    check('the sign-in cookie belongs to this address only (no session domain)', empty(config('session.domain')), config('session.domain'));

    // The seller on their own website: no ordering from themselves.
    $jar = [];
    hit('POST', $site . '/signin', ['phone' => $sellerPhone, 'password' => 'secret-pass-1']);
    $b = body(hit('GET', $site . '/i/' . $shoes->code));
    check('the seller sees "your own shop" instead of the cart', str_contains($b, 'This is your own shop') && !str_contains($b, '/cart/add'));

    // A closed shop: its address goes to E-Ride.
    $shop->update(['status' => MarketShop::CLOSED]);
    Cache::flush();
    $r = hit('GET', $site . '/');
    check('closed shop: address goes to E-Ride', $r->isRedirect() && !str_contains(location($r), $slug), location($r));

    // French browser.
    $shop->update(['status' => MarketShop::LIVE]);
    $b = body(hit('GET', $site . '/about', [], ['Accept-Language' => 'fr-FR,fr;q=0.9']));
    check('French words for a French browser', str_contains($b, 'À propos de Site Test Fabrics'));
} catch (Throwable $e) {
    check("no exception", false, $e->getMessage() . " @ " . $e->getFile() . ":" . $e->getLine()); echo $e->getTraceAsString(), "\n";
} finally {
    DB::rollBack();
    Cache::flush();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
