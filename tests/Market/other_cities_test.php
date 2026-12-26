<?php
/*
 * The Market between cities: finding things in other cities, which shops send where and at what
 * price, the order and its parcel (sent, arrived, never came), the limits set by E-Ride and the
 * page a link opens. Rolled back; no push leaves the machine.
 * Run from anywhere: php tests/Market/other_cities_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\MarketManagement\Entities\MarketAuction;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketOrder;
use Modules\MarketManagement\Entities\MarketReport;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\OtherCities;
use Modules\MarketManagement\Service\MarketOrderService;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;

const HERE = ['lat' => 5.96, 'lng' => 10.15];           // Bamenda
const DOUALA = ['lat' => 4.048, 'lng' => 9.70];
const YAOUNDE = ['lat' => 3.866, 'lng' => 11.516];
const M = '/api/customer/market/';

function setting(string $key, $value): void
{
    updateBusinessSetting(keyName: 'market_' . $key, settingType: 'market_settings', value: (string)$value);
    \App\Lib\BusinessSettingCache::flush();
}

run(function () {
    Http::fake(fn() => Http::response(['name' => 'x', 'access_token' => 't', 'expires_in' => 3600], 200));
    onlyTestZones();
    DB::table('cities')->delete();
    DB::table('market_shops')->update(['status' => 'closed']);
    foreach (['enabled' => 1, 'far_enabled' => 1, 'far_who' => 'verified', 'far_max_total' => 0, 'far_max_days' => 14, 'far_close_days' => 14, 'before_pay_verified_only' => 1, 'open_orders_per_buyer' => 5] as $k => $v) {
        setting($k, $v);
    }
    $bamenda = testZone('Bamenda', 5.96, 10.155, 14);
    CityList::seed();
    price($bamenda);
    $id = fn(string $slug) => (int)City::where('slug', $slug)->value('id');
    $body = fn($b) => json_encode($b, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $titles = fn($b) => collect($b['data']['items'] ?? [])->pluck('title')->all();
    $reach = fn($b, $t) => collect($b['data']['items'] ?? [])->firstWhere('title', $t)['reach'] ?? null;

    $shop = fn(string $name, array $at, bool $verified = true) => MarketShop::create(['user_id' => person($name . ' owner')->id, 'kind' => 'shop', 'name' => $name,
        'slug' => Str::slug($name) . '-' . Str::lower(Str::random(5)), 'status' => 'live', 'taking_orders' => true, 'fulfilment' => ['pickup', 'eride', 'seller'],
        'pay_methods' => ['momo_delivery', 'pickup', 'before'], 'pickup_lat' => $at['lat'], 'pickup_lng' => $at['lng'], 'verified_at' => $verified ? now() : null])->fresh();
    $item = fn(MarketShop $s, string $title, array $more = []) => MarketItem::create($more + ['shop_id' => $s->id, 'code' => Str::lower(Str::random(8)), 'title' => $title,
            'price' => 10000, 'condition' => 'new', 'status' => 'live', 'quantity' => 5, 'pickup' => true, 'category' => 'fashion'])->fresh();
    $bShop = $shop('Bamenda Style', HERE);
    $dShop = $shop('Douala Mode', DOUALA);
    $dPlain = $shop('Akwa Corner', DOUALA, false);
    $yShop = $shop('Mokolo Store', YAOUNDE);
    $item($bShop, 'Leather sandals');
    $bag = $item($dShop, 'Leather handbag');
    $sofa = $item($dShop, 'Leather sofa', ['far' => false]);
    $item($dPlain, 'Leather belt');
    $case = $item($yShop, 'Leather wallet case');
    $item($yShop, 'Leather craft guide', ['condition' => 'digital', 'digital_kind' => 'ebook']);
    $rider = person('Rider', 'customer', ['city_id' => $id('bamenda')]);
    $owner = fn(MarketShop $s) => $s->owner()->first();

    /* ------------------------------------------------------------ the shop's choice */
    $send = fn(MarketShop $s, array $d) => api('POST', M . 'shop/sending', $d, $owner($s));
    [$code, $b] = $send($dPlain, ['on' => 1, 'cities' => [['city_id' => $id('bamenda'), 'price' => 1500]]]);
    check('a shop that is not verified cannot sell to other cities', $code !== 200 && str_contains($body($b), 'Verified'), $b);
    [$code, $b] = $send($dShop, ['on' => 1, 'cities' => []]);
    check('at least one city', $code !== 200 && str_contains($body($b), 'at least one city'), $b);
    [$code, $b] = $send($dShop, ['on' => 1, 'cities' => [['city_id' => $id('douala'), 'price' => 500]]]);
    check('not its own city', $code !== 200 && str_contains($body($b), 'Your shop is in Douala'), $b);
    [$code] = $send($dShop, ['on' => 1, 'cities' => [['city_id' => 999999, 'price' => 500]]]);
    check('only cities of the list', $code !== 200);
    [$code] = $send($dShop, ['on' => 1, 'cities' => [['city_id' => $id('bamenda'), 'price' => -5]]]);
    check('no price below zero', $code !== 200);
    [$code, $b] = $send($dShop, ['on' => 1, 'pay' => 'both', 'cities' => json_encode([
        ['city_id' => $id('bamenda'), 'way' => 'bus', 'agency' => 'Vatican Express', 'price' => 2000, 'days' => 2],
        ['city_id' => $id('buea'), 'way' => 'own', 'agency' => 'nobody', 'price' => 1000, 'collect' => 1, 'days' => 99],
    ])]);
    $mine = $b['data']['sending'] ?? [];
    check('Bamenda by bus, Buea by itself: no agency, no counter, days within the limit', $code === 200 && $mine['active'] && count($mine['cities']) === 2 && $mine['cities'][0]['city'] === 'Bamenda'
        && $mine['cities'][1]['collect'] === false && $mine['cities'][1]['agency'] === null && $mine['cities'][1]['days'] === 14, $b);
    $dShop = $dShop->fresh();
    check('Limbe, served with Buea, too', OtherCities::to($dShop, Cities::get($id('limbe')))?->price === 1000.0);
    check('Yaoundé is not in the list: no', OtherCities::to($dShop, Cities::get($id('yaounde'))) === null);
    [$code, $b] = $send($yShop, ['on' => 1, 'pay' => 'before', 'cities' => [['city_id' => null, 'way' => 'courier', 'price' => 3000, 'collect' => 1, 'days' => 3]]]);
    $yShop = $yShop->fresh();
    check('"all other cities"', OtherCities::to($yShop, Cities::get($id('bamenda')))?->price === 3000.0 && OtherCities::to($yShop, Cities::get($id('yaounde'))) === null, $b);

    /* ------------------------------------------------------------ finding */
    [, $b] = api('GET', M . 'feed', HERE + ['scope' => 'here'], $rider);
    check('my city only, and what the others have, by city', $titles($b) === ['Leather sandals'] && $b['data']['where']['elsewhere'] === 5
        && collect($b['data']['where']['cities'])->pluck('items', 'name')->all() == ['Douala' => 3, 'Yaoundé' => 2] && $b['data']['where']['home']['name'] === 'Bamenda', $b['data']['where'] ?? $b);
    [, $b] = api('GET', M . 'feed', HERE + ['scope' => 'elsewhere'], $rider);
    check('the other cities: what can come here first', count($titles($b)) === 5 && $b['data']['total'] === 5
        && !array_diff(array_slice($titles($b), 0, 3), ['Leather handbag', 'Leather wallet case', 'Leather craft guide']), $titles($b));
    $r = $reach($b, 'Leather handbag');
    check('the handbag comes: price, days, from where', $r['way'] === 'sends' && $r['send']['price'] == 2000 && $r['send']['days'] === 2 && $r['city'] === 'Douala' && $r['to'] === 'Bamenda', $r);
    check('the sofa does not travel, nor from a shop that is not verified: collect in Douala', $reach($b, 'Leather sofa')['way'] === 'pickup' && $reach($b, 'Leather belt')['way'] === 'pickup');
    check('an e-book has no city', $reach($b, 'Leather craft guide')['way'] === 'online');
    [, $b] = api('GET', M . 'feed', HERE + ['scope' => 'elsewhere', 'sends' => 1], $rider);
    check('only what is sent here', count($titles($b)) === 2 && !array_diff($titles($b), ['Leather handbag', 'Leather wallet case']), $titles($b));
    [, $b] = api('GET', M . 'feed', HERE + ['q' => 'handbag', 'scope' => 'here'], $rider);
    check('a search: none in Bamenda, one in Douala', $titles($b) === [] && $b['data']['where']['elsewhere'] === 1 && $b['data']['where']['cities'][0]['name'] === 'Douala', $b['data']['where'] ?? $b);
    [, $b] = api('GET', M . 'feed', HERE + ['q' => 'lether', 'scope' => 'elsewhere', 'limit' => 2], $rider);
    check('a misspelt search elsewhere, page by page', count($titles($b)) === 2 && $b['data']['total'] === 5, [$titles($b), $b['data']['total']]);
    [, $b] = api('GET', M . 'feed', HERE + ['city' => $id('douala'), 'scope' => 'here'], $rider);
    $r = $reach($b, 'Leather handbag');
    check('looking in Douala from Bamenda: still "sends to Bamenda"', count($titles($b)) === 3 && $r['to'] === 'Bamenda' && $r['way'] === 'sends' && $b['data']['where']['city']['name'] === 'Douala', $b['data']['where'] ?? $b);
    [, $b] = api('GET', M . 'feed', DOUALA + ['scope' => 'here'], person('Doualais'));
    check('somebody in Douala: theirs, nothing about sending', count($titles($b)) === 3 && $reach($b, 'Leather handbag')['way'] === 'here');
    [, $b] = api('GET', M . 'feed', HERE, $rider);
    check('an app that does not know cities: everything, its own city first', ($titles($b)[0] ?? '') === 'Leather sandals' && count($titles($b)) === 6, $titles($b));
    [, $b] = api('GET', M . 'cities', HERE, $rider);
    $c = $b['data']['cities'] ?? [];
    check('the list of cities: mine first, then those with something', ($c[0]['name'] ?? '') === 'Bamenda' && $c[0]['mine'] && $c[1]['name'] === 'Douala' && $c[1]['items'] === 3 && count($c) > 40, array_slice($c, 0, 3));
    [, $b] = api('GET', M . 'items/' . $bag->code, HERE, $rider);
    check('the item says it too', $b['data']['reach']['way'] === 'sends' && $b['data']['far'] === true, $b['data']['reach'] ?? $b);
    [, $b] = api('GET', M . 'items/' . $bag->code, [], $rider);
    check('without a position: from the city I was last seen in', $b['data']['reach']['way'] === 'sends');
    [, $b] = api('GET', M . 'shops/' . $dShop->slug, HERE, $rider);
    check('and the shop: where it sends', $b['data']['city'] === 'Douala' && count($b['data']['sends_to']) === 2 && $b['data']['far_pay_methods'] === ['before', 'momo_delivery'] && !isset($b['data']['sending']), $b['data'] ?? $b);

    /* ------------------------------------------------------------ ordering */
    $order = fn(MarketShop $s, array $codes, array $more = [], $who = null) => api('POST', M . 'orders', $more + ['shop' => $s->slug, 'lines' => array_map(fn($c) => ['item' => $c, 'qty' => 1], $codes),
            'fulfilment' => 'send', 'city' => $id('bamenda'), 'pay_method' => 'before'], $who ?? person('Buyer', 'customer', ['city_id' => $id('bamenda')]));
    [$code, $b] = $order($dShop, [$sofa->code]);
    check('the sofa cannot be sent', $code !== 200 && str_contains($body($b), 'cannot be sent'), $b);
    [$code, $b] = $order($dShop, [$bag->code], ['city' => $id('yaounde')]);
    check('nor anything to Yaoundé', $code !== 200 && str_contains($body($b), 'does not send to Yaoundé'), $b);
    [$code, $b] = $order($dShop, [$bag->code], ['city' => $id('douala')]);
    check('nor inside its own city', $code !== 200 && str_contains($body($b), 'in Douala too'), $b);
    [$code, $b] = $order($dShop, [$bag->code], ['city' => $id('buea')]);
    check('brought by the shop itself: it needs an address', $code !== 200 && str_contains($body($b), 'Say where in Buea'), $b);
    [$code, $b] = $order($dShop, [$bag->code], ['pay_method' => 'pickup']);
    check('and a way to pay that works from afar', $code !== 200 && str_contains($body($b), 'how you will pay'), $b);
    [$code, $b] = $order($dShop, [$bag->code], ['fulfilment' => 'seller', 'pay_method' => 'momo_delivery', 'drop_lat' => HERE['lat'], 'drop_lng' => HERE['lng']]);
    check('the shop\'s own delivery stays in its city', $code !== 200 && str_contains($body($b), 'Douala only'), $b);
    setting('far_max_total', 5000);
    [$code, $b] = $order($dShop, [$bag->code]);
    check('above what E-Ride allows paid before sending', $code !== 200 && str_contains($body($b), 'paid before sending'), $b);
    [$code] = $order($dShop, [$bag->code], ['pay_method' => 'momo_delivery']);
    check('but not when paid on arrival', $code === 200);
    setting('far_max_total', 0);

    $buyer = person('Ngwa', 'customer', ['city_id' => $id('bamenda')]);
    $seller = $owner($dShop);
    [$code, $b] = $order($dShop, [$bag->code], ['drop_address' => 'Commercial Avenue'], $buyer);
    $o = $b['data'] ?? [];
    check('taken: 10,000 and 2,000 for sending', $code === 200 && $o['payable'] == 12000 && $o['requested_total'] == 10000 && $o['send']['city'] === 'Bamenda' && $o['send']['from'] === 'Douala' && $o['send']['agency'] === 'Vatican Express', $b);
    $act = function (string $what, $who, array $d = []) use (&$o) {
        return api('POST', M . 'orders/' . $o['id'] . '/' . $what, $d, $who);
    };
    $line = function () use (&$o) {
        return ['lines' => [['id' => MarketOrder::find($o['id'])->lines()->first()->id, 'qty' => 1]]];
    };
    $send($dShop, ['on' => 1, 'pay' => 'both', 'cities' => [['city_id' => $id('bamenda'), 'way' => 'bus', 'price' => 9000, 'days' => 5]]]);
    [, $b] = api('GET', M . 'orders/' . $o['id'], [], $seller);
    check('the shop changes its price: this order keeps its own', $b['data']['payable'] == 12000 && !isset($b['data']['receiver']), $b['data'] ?? $b);
    [$code] = $act('sent', $seller);
    check('not sent before it is confirmed', $code !== 200);
    [$code, $b] = $act('respond', $seller, $line());
    check('confirmed: the seller has the name and phone for the agency', $code === 200 && $b['data']['status'] === 'confirmed' && $b['data']['receiver']['phone'] === $buyer->phone && $b['data']['drop_address'] === 'Commercial Avenue', $b);
    [, $b] = api('GET', M . 'orders/' . $o['id'], [], $buyer);
    check('no code to give for a parcel', !isset($b['data']['receive_code']) && $b['data']['send']['can_receive'] === false && $b['data']['send']['can_say_missing'] === false, $b['data'] ?? $b);
    [$code] = $act('received', $buyer);
    check('nor received before it is sent', $code !== 200);
    [$code] = $act('missing', $buyer);
    check('nor missing the same day', $code !== 200);
    [$code] = $act('sent', $buyer);
    check('only the shop says it is sent', $code !== 200);
    [$code] = $act('trip', $seller, ['trip_id' => (string)Str::uuid()]);
    check('no E-Ride rider for another city', $code !== 200);
    [$code, $b] = $act('sent', $seller, ['agency' => 'Garanti', 'ref' => 'GX-4471']);
    check('sent with the receipt number, expected in 2 days', $code === 200 && $b['data']['status'] === 'on_the_way' && $b['data']['send']['agency'] === 'Garanti' && $b['data']['send']['parcel_ref'] === 'GX-4471'
        && Carbon::parse($b['data']['send']['arrive_by'])->setTimezone(config('app.timezone'))->isSameDay(now()->addDays(2)), $b);
    [$code, $b] = $act('complete', $seller, ['code' => MarketOrder::find($o['id'])->receive_code]);
    check('the shop cannot close it with a code', $code !== 200 && str_contains($body($b), 'do not need a code'), $b);
    [$code, $b] = $act('cancel', $buyer, ['reason' => 'changed my mind']);
    check('the buyer cannot cancel a parcel on the road', $code !== 200 && str_contains($body($b), 'on its way'), $b);
    $activity = fn($who) => $body(api('GET', '/api/customer/activity', [], $who)[1]);
    check('in "your activity": on its way', str_contains($activity($buyer), '"market_order"') && !str_contains($activity($buyer), 'market_order_arrived'), $activity($buyer));

    /* ------------------------------------------------------------ the days pass */
    $service = app(MarketOrderService::class);
    $today = now();
    $later = fn(int $days, int $hour = 10) => Carbon::setTestNow($today->copy()->addDays($days)->setTime($hour, 0));
    $later(3);
    $n = $service->tick();
    check('the day after it should be here: asked, once', $n['arrival_asked'] === 1 && $service->tick()['arrival_asked'] === 0, $n);
    check('and first in "your activity"', str_contains($activity($buyer), 'market_order_arrived'), $activity($buyer));
    [$code, $b] = $act('missing', $buyer, ['note' => 'The agency has nothing in my name']);
    check('not arrived: said to the shop', $code === 200 && $b['data']['send']['missing_at'] !== null && $b['data']['send']['can_say_missing'] === false && $b['data']['send']['can_receive'] === true, $b);
    $report = MarketReport::where('shop_id', $dShop->id)->where('reason', 'not_arrived')->first();
    check('and to E-Ride', $report && $report->status === 'open' && str_contains($report->note, $o['code']) && str_contains($report->note, 'Paid before'), $report?->toArray());
    check('the seller has it to settle', str_contains($activity($seller), 'market_sell_missing'), $activity($seller));
    $later(40);
    check('it never closes by itself', $service->tick()['arrival_closed'] === 0 && MarketOrder::find($o['id'])->status === 'on_the_way');
    [$code, $b] = $act('received', $buyer);
    check('found after all: complete, the report closes, to be rated', $code === 200 && $b['data']['status'] === 'completed' && $b['data']['can_review'] === true && $report->fresh()->status === 'kept', $b);
    check('the piece is sold, not given back', $bag->fresh()->quantity === 4, $bag->fresh()->quantity);
    Carbon::setTestNow($today);

    [$code, $b] = $order($yShop, [$case->code], [], $buyer);
    $o = $b['data'] ?? [];
    check('sending paid at the agency: not in what the shop is paid', $code === 200 && $o['payable'] == 10000 && $o['send']['price'] == 3000 && $o['send']['collect'] === true, $b);
    $act('respond', $owner($yShop), $line());
    [$code, $b] = $act('ready', $owner($yShop));
    check('an older seller app says "ready": it is sent', $code === 200 && $b['data']['status'] === 'on_the_way', $b);
    $later(5, 6);
    check('nobody is asked at 6 in the morning', $service->tick()['arrival_asked'] === 0);
    $later(5);
    $service->tick();
    $later(20);
    check('nobody complained for two weeks: closed as received', $service->tick()['arrival_closed'] === 1 && MarketOrder::find($o['id'])->status === 'completed');
    Carbon::setTestNow($today);

    [, $b] = $order($yShop, [$case->code], ['note' => 'second'], $buyer);
    $o = $b['data'] ?? [];
    $act('respond', $owner($yShop), $line());
    $later(6);
    [$code, $b] = $act('missing', $buyer, ['note' => 'Never sent']);
    check('paid and never sent at all: the buyer can say so', $code === 200, $b);
    [$code, $b] = $act('cancel', $owner($yShop), ['reason' => 'Money given back']);
    check('the shop gives the money back and closes it', $code === 200 && $b['data']['status'] === 'cancelled', $b);
    Carbon::setTestNow();

    /* ------------------------------------------------------------ an auction won from afar */
    $lot = $item($yShop, 'Leather jacket', ['sale_type' => 'auction', 'quantity' => 1]);
    $auction = MarketAuction::create(['item_id' => $lot->id, 'seller_id' => $yShop->user_id, 'start_price' => 5000, 'step' => 500, 'status' => 'live', 'ends_at' => now()->addDay()]);
    $won = $service->createForAuction($auction, $buyer, 7000);
    check('an auction won from another city is sent there', $won->fulfilment === 'send' && $won->send_fee === 3000.0 && $won->pay_method === 'before', $won->toArray());

    /* ------------------------------------------------------------ E-Ride's switches */
    $way = fn() => api('GET', M . 'items/' . $bag->code, HERE, $rider)[1]['data']['reach'] ?? null;
    $dShop->fresh()->update(['verified_at' => null]);
    check('the badge taken away: it no longer sends', $way()['way'] === 'pickup', $way());
    [$code] = $order($dShop, [$bag->code]);
    check('nor takes such orders', $code !== 200);
    setting('far_who', 'everyone');
    check('open to every shop: it does', $way()['way'] === 'sends', $way());
    [, $b] = api('GET', M . 'shops/' . $dShop->slug, HERE, $rider);
    check('but only verified shops are paid before', $b['data']['far_pay_methods'] === ['momo_delivery'], $b['data']['far_pay_methods'] ?? $b);
    setting('far_enabled', 0);
    check('switched off: collect it there', $way()['way'] === 'pickup' && $way()['other_city'] === true, $way());
    [, $b] = api('GET', M . 'meta', HERE, $rider);
    check('the app knows', $b['data']['far']['on'] === false, $b['data']['far'] ?? $b);
    setting('far_enabled', 1);
    setting('far_who', 'verified');
    $dShop->fresh()->update(['verified_at' => now()]);

    /* ------------------------------------------------------------ staff, the assistant, the web */
    $staff = person('Staff');
    \Modules\MarketManagement\Entities\MarketShopStaff::forceCreate(['shop_id' => $dShop->id, 'user_id' => $staff->id, 'role' => 'manager',
        'permissions' => json_encode(\Modules\MarketManagement\Lib\ShopTeam::PERMISSIONS), 'status' => 'active']);
    [$code, $b] = api('POST', M . 'shop/sending', ['on' => 0], $staff, ['X-Shop-As' => $dShop->id]);
    check('prices of sending are the owner\'s', $code !== 200 && str_contains($body($b), 'owner') && $dShop->fresh()->sends_far === true, $b);
    $a = json_encode(\Modules\AssistantManagement\Lib\CatalogSearch::search('handbag', HERE['lat'], HERE['lng'], ['market'], 'en', Cities::at(HERE['lat'], HERE['lng'])), JSON_UNESCAPED_UNICODE);
    check('the assistant says it comes here', str_contains($a, 'Leather handbag') && str_contains($a, 'ends to Bamenda'), $a);
    foreach (['web.item' => ['url' => 'x', 'shopUrl' => 'x', 'cover' => null, 'strongWarning' => false, 'auction' => null, 'getAppUrl' => 'x', 'openApp' => 'x']] as $view => $more) {
        $t = \Modules\MarketManagement\Http\Controllers\Web\MarketPageController::wordsFor(\Illuminate\Http\Request::create('/', 'GET', [], [], [], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $html = view('marketmanagement::' . $view, $more + ['t' => $t, 'item' => $bag->fresh(), 'shop' => $dShop->fresh()])->render();
        check('the page a link opens says where it sends, in French', str_contains($html, 'Envoie dans d’autres villes : Bamenda'), mb_substr(strip_tags($html), 0, 500));
    }
});
