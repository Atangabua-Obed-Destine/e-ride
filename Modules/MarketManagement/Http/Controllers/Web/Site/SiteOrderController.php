<?php

namespace Modules\MarketManagement\Http\Controllers\Web\Site;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketOrder;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\MarketSite;
use Modules\MarketManagement\Lib\OtherCities;
use Modules\ZoneManagement\Lib\Cities;
use Modules\MarketManagement\Service\MarketOrderService;
use Modules\TripManagement\Lib\PaymentWays;

/**
 * The cart (in the website's session), sending the order, and following it. Orders go through the
 * Market's own order service, so the shop answers them in the app exactly like orders from the app.
 * Nothing is paid on the website.
 */
class SiteOrderController extends SiteBase
{
    public function __construct(protected MarketOrderService $orders)
    {
    }

    public function add(Request $request): RedirectResponse
    {
        $shop = $this->shop($request);
        $t = $this->words($request);
        $item = MarketItem::with('photos')->where('shop_id', $shop->id)->where('code', (string)$request->input('item'))->first();
        if (!$item) {
            return $this->to('');
        }
        $back = 'i/' . $item->code;
        if (!$item->orderable() || !$shop->acceptsOrders()) {
            return $this->to($back)->withErrors(['cart' => $t['not_taking_orders']]);
        }
        $colour = $this->option($request->input('colour'));
        $size = $this->option($request->input('size'));
        if ($item->colours() !== [] && !in_array($colour, array_column($item->colours(), 'name'), true)) {
            return $this->to($back)->withInput()->withErrors(['colour' => $t['colour'] . ': ' . $t['choose']]);
        }
        if ($item->sizes() !== [] && !in_array($size, $item->sizes(), true)) {
            return $this->to($back)->withInput()->withErrors(['size' => $t['size'] . ': ' . $t['choose']]);
        }
        $colour = $item->colours() !== [] ? $colour : null;
        $size = $item->sizes() !== [] ? $size : null;
        $qty = max(1, min(999, (int)$request->input('qty', 1)));
        $cart = MarketSite::cart();
        $found = false;
        foreach ($cart as &$line) {
            if ($line['item'] === $item->code && $line['colour'] === $colour && $line['size'] === $size) {
                $line['qty'] = min(999, $line['qty'] + $qty);
                $found = true;
            }
        }
        unset($line);
        if (!$found) {
            $cart[] = ['item' => $item->code, 'colour' => $colour, 'size' => $size, 'qty' => $qty];
        }
        MarketSite::saveCart($cart);
        return $this->to($back)->with('site_added', true);
    }

    public function cart(Request $request): Response
    {
        $shop = $this->shop($request);
        return $this->page($request, 'cart', $this->priced($shop) + ['noindex' => true]);
    }

    /** Changes a line's quantity (0 removes it). */
    public function update(Request $request): RedirectResponse
    {
        $this->shop($request);
        $cart = MarketSite::cart();
        $i = (int)$request->input('line', -1);
        if (isset($cart[$i])) {
            $qty = (int)$request->input('qty', 0);
            if ($qty < 1 || $request->has('remove')) {
                unset($cart[$i]);
            } else {
                $cart[$i]['qty'] = min(999, $qty);
            }
            MarketSite::saveCart(array_values($cart));
        }
        return $this->to('cart');
    }

    public function checkout(Request $request): Response|RedirectResponse
    {
        $shop = $this->shop($request);
        $priced = $this->priced($shop);
        if ($priced['lines'] === []) {
            return $this->to('cart');
        }
        return $this->page($request, 'checkout', $priced + [
            'fulfilments' => $shop->fulfilmentList(),
            'payMethods' => $this->payMethods($shop),
            'sendCities' => $cities = $this->sendCities($shop, $priced, $this->words($request)),
            'sendPay' => $cities ? OtherCities::payMethods($shop) : [],
            'shopCity' => Cities::label(Cities::get($shop->city_id), $this->words($request)['lang']),
            'myCity' => Cities::get($this->user()?->city_id)['id'] ?? null,
            'ownShop' => $this->user()?->id === $shop->user_id,
            'noindex' => true,
        ]);
    }

    public function place(Request $request): RedirectResponse
    {
        $shop = $this->shop($request);
        $t = $this->words($request);
        $user = $this->user();
        $cart = MarketSite::cart();
        if ($cart === []) {
            return $this->to('cart');
        }
        $input = [
            'fulfilment' => (string)$request->input('fulfilment'),
            'pay_method' => (string)$request->input('pay_method'),
            'note' => mb_substr((string)$request->input('note', ''), 0, 500),
        ];
        $far = $input['fulfilment'] === MarketOrder::SEND;
        if ($far) {
            $input = ['pay_method' => (string)$request->input('send_pay'), 'city' => (int)$request->input('city'),
                'drop_address' => mb_substr(trim((string)$request->input('send_address', '')), 0, 191)] + $input;
        }
        if (in_array($input['fulfilment'], ['eride', 'seller'], true)) {
            $lat = $request->input('drop_lat');
            $lng = $request->input('drop_lng');
            if (!is_numeric($lat) || !is_numeric($lng) || abs((float)$lat) > 90 || abs((float)$lng) > 180) {
                return $this->to('checkout')->withInput()->withErrors(['drop' => $t['location_fail']]);
            }
            $input += ['drop_lat' => (float)$lat, 'drop_lng' => (float)$lng, 'drop_address' => mb_substr(trim((string)$request->input('drop_address', '')), 0, 191)];
        }
        if (!$far && !in_array($input['pay_method'], $this->payMethods($shop), true)) {
            return $this->to('checkout')->withInput()->withErrors(['pay_method' => $t['how_pay']]);
        }
        try {
            $order = $this->orders->place($user, $shop, $cart, $input);
        } catch (ValidationException $e) {
            return $this->to('checkout')->withInput()->withErrors(['order' => $this->reason($e) ?: $t['try_again']]);
        }
        MarketSite::saveCart([]);
        return $this->to('orders/' . $order->code)->with('site_sent', true);
    }

    public function orders(Request $request): Response
    {
        $shop = $this->shop($request);
        $orders = MarketOrder::with('lines')->where('buyer_id', $this->user()->id)->where('shop_id', $shop->id)->latest()->limit(50)->get();
        return $this->page($request, 'orders', ['orders' => $orders, 'noindex' => true]);
    }

    public function order(Request $request, string $code): Response
    {
        $order = $this->find($request, $code);
        if (!$order) {
            return $this->missing($request);
        }
        return $this->page($request, 'order', ['order' => $order, 'noindex' => true]);
    }

    /** For the order page to update itself: what would change on it. */
    public function state(Request $request, string $code): JsonResponse
    {
        $order = $this->find($request, $code);
        return response()->json($order ? ['status' => $order->status, 'at' => $order->updated_at?->timestamp] : ['status' => null], $order ? 200 : 404)
            ->header('Cache-Control', 'no-store');
    }

    public function agree(Request $request, string $code): RedirectResponse
    {
        return $this->act($request, $code, fn(MarketOrder $o) => $this->orders->agree($this->user(), $o));
    }

    public function cancel(Request $request, string $code): RedirectResponse
    {
        $reason = mb_substr(trim((string)$request->input('reason', '')), 0, 300);
        return $this->act($request, $code, fn(MarketOrder $o) => $this->orders->cancel($this->user(), $o, $reason !== '' ? $reason : null));
    }

    /** The parcel from another city: here, or never came. */
    public function received(Request $request, string $code): RedirectResponse
    {
        return $this->act($request, $code, fn(MarketOrder $o) => $this->orders->received($this->user(), $o));
    }

    public function notArrived(Request $request, string $code): RedirectResponse
    {
        return $this->act($request, $code, fn(MarketOrder $o) => $this->orders->missing($this->user(), $o, (string)$request->input('note', '')));
    }

    /** The cities this cart can be sent to, with "2,000 FCFA, about 2 days"; none when an item cannot travel. */
    protected function sendCities(MarketShop $shop, array $priced, array $t): array
    {
        if (!OtherCities::active($shop) || collect($priced['lines'])->contains(fn($l) => $l['model'] && !$l['model']->far)) {
            return [];
        }
        $out = [];
        foreach (Cities::all() as $city) {
            if ($s = OtherCities::to($shop, $city)) {
                $price = $s->price > 0 ? getCurrencyFormat($s->price) : $t['send_free'];
                $out[] = ['id' => $city['id'], 'name' => Cities::label($city, $t['lang']), 'price' => $s->price, 'collect' => $s->collect,
                    'line' => $price . ($s->collect && $s->price > 0 ? ' (' . $t['at_agency'] . ')' : '') . ', ' . ($s->days === 1 ? $t['one_day'] : str_replace(':n', (string)$s->days, $t['n_days']))];
            }
        }
        usort($out, fn($a, $b) => strcmp(Cities::plain($a['name']), Cities::plain($b['name'])));
        return $out;
    }

    protected function act(Request $request, string $code, callable $do): RedirectResponse
    {
        $order = $this->find($request, $code);
        if (!$order) {
            return $this->to('orders');
        }
        try {
            $do($order);
        } catch (ValidationException $e) {
            return $this->to('orders/' . $order->code)->withErrors(['order' => $this->reason($e) ?: $this->words($request)['try_again']]);
        }
        return $this->to('orders/' . $order->code);
    }

    protected function find(Request $request, string $code): ?MarketOrder
    {
        return MarketOrder::with('lines')->where('code', $code)->where('shop_id', $this->shop($request)->id)
            ->where('buyer_id', $this->user()?->id)->first();
    }

    /**
     * The cart with today's prices: lines with their item (null when it can no longer be ordered),
     * the unit price (wholesale counts all pieces of the item), and the total.
     */
    protected function priced(MarketShop $shop): array
    {
        $cart = MarketSite::cart();
        $items = MarketItem::with('photos')->where('shop_id', $shop->id)->whereIn('code', array_column($cart, 'item'))->get()->keyBy('code');
        $pieces = [];
        foreach ($cart as $line) {
            $pieces[$line['item']] = ($pieces[$line['item']] ?? 0) + (int)$line['qty'];
        }
        $lines = [];
        $total = 0.0;
        $blocked = false;
        foreach ($cart as $i => $line) {
            $item = $items->get($line['item']);
            $item?->setRelation('shop', $shop);
            $ok = $item && $item->orderable() && $item->stockFor($line['colour'], $line['size']) >= $line['qty'];
            [$unit, $wholesale] = $item ? $item->unitPriceFor($pieces[$line['item']]) : [0.0, false];
            if ($ok) {
                $total += $unit * $line['qty'];
            } else {
                $blocked = true;
            }
            $lines[] = $line + ['index' => $i, 'model' => $item, 'ok' => $ok, 'unit' => $unit, 'wholesale' => $wholesale,
                    'left' => $item ? $item->stockFor($line['colour'], $line['size']) : 0];
        }
        return [
            'lines' => $lines,
            'cartTotal' => $total,
            'blocked' => $blocked || ($shop->min_order && $total < $shop->min_order) || !$shop->acceptsOrders(),
            'belowMin' => $shop->min_order && $total < $shop->min_order,
        ];
    }

    /** The shop's ways to be paid, without cash when E-Ride has cash switched off. */
    protected function payMethods(MarketShop $shop): array
    {
        $list = $shop->payMethodList();
        if (!PaymentWays::cash()) {
            $list = array_values(array_diff($list, ['cash_delivery'])) ?: $list;
        }
        return $list;
    }

    protected function option(mixed $value): ?string
    {
        $value = trim((string)$value);
        return $value === '' ? null : mb_substr($value, 0, 60);
    }
}
