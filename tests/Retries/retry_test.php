<?php
/*
 * A request sent again after the phone lost the network must not do the thing twice:
 * Mobile Money links, food orders, Market orders and bookings, chat messages, Market posts.
 * Everything runs in one transaction that is rolled back. No payment leaves the machine.
 * Run from anywhere: php tests/Retries/retry_test.php
 */
putenv('CACHE_DRIVER=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'broadcasting.default' => 'null']);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Gateways\Entities\PaymentRequest;
use Modules\Gateways\Library\Payer;
use Modules\Gateways\Library\Payment as PaymentInfo;
use Modules\Gateways\Library\Receiver;
use Modules\Gateways\Traits\Payment;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Service\StoreOrderService;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail) . ']' : '') . "\n";
}
function call(object $o, string $method, array $args)
{
    $m = new ReflectionMethod($o, $method);
    $m->setAccessible(true);
    return $m->invokeArgs($o, $args);
}

DB::beginTransaction();
try {
    /* ---------------- Mobile Money: one open payment per thing and amount */
    $maker = new class {
        use Payment;
    };
    $payer = new Payer('Test', 'test@example.com', '670000000', '');
    $receiver = new Receiver('receiver_name', 'example.png');
    $attr = (string)Str::uuid();
    $info = fn(float $amount, string $hook = 'trip_payment_update', ?string $attribute = null) => new PaymentInfo(
        hook: $hook, currencyCode: 'XAF', paymentMethod: 'fapshi', paymentPlatform: 'app', payerId: 'payer-1',
        receiverId: '100', additionalData: ['n' => $amount], paymentAmount: $amount, externalRedirectLink: null,
        attribute: 'trip_request', attributeId: $attribute ?? $attr,
    );
    $id = fn(string $link) => (string)parse_url($link, PHP_URL_QUERY) === '' ? '' : explode('=', parse_url($link, PHP_URL_QUERY))[1];

    $a = $id($maker->generate_link($payer, $info(1500), $receiver));
    $b = $id($maker->generate_link($payer, $info(1500), $receiver));
    check('Pay tapped twice for the same trip and amount: one payment', $a !== '' && $a === $b, [$a, $b]);
    check('only one payment request saved', PaymentRequest::where('attribute_id', $attr)->count() === 1);
    $c = $id($maker->generate_link($payer, $info(2000), $receiver));
    check('a different amount (a tip added) is a new payment', $c !== $a);
    PaymentRequest::whereKey($a)->update(['is_paid' => 1]);
    $d = $id($maker->generate_link($payer, $info(1500), $receiver));
    check('once paid, a new payment is a new one', $d !== $a);
    $e = $id($maker->generate_link($payer, $info(1500, 'trip_deposit_paid'), $receiver));
    check('another hook (deposit vs fare) is its own payment', $e !== $d);
    $f = $id($maker->generate_link($payer, $info(1500, 'trip_payment_update', (string)Str::uuid()), $receiver));
    check('another trip is its own payment', $f !== $d);
    PaymentRequest::whereKey($d)->update(['created_at' => now()->subHours(30)]);
    $g = $id($maker->generate_link($payer, $info(1500), $receiver));
    check('a payment older than the link lifetime is not reused', $g !== $d);

    /* ---------------- Food & Shops: the same basket twice in two minutes */
    $orders = app(StoreOrderService::class);
    $model = StoreOrder::with('items')->has('items')->latest('created_at')->first();
    if (!$model) {
        echo "skip food orders: no local order with items to copy\n";
    } else {
        $copy = $model->replicate();
        $copy->id = (string)Str::uuid();
        $copy->status = StoreOrder::AWAITING_CONFIRMATION;
        $copy->placed_at = now();
        $copy->save();
        foreach ($model->items as $line) {
            $copy->items()->create($line->only(['store_item_id', 'name', 'unit_price', 'quantity', 'line_total']));
        }
        $customer = Modules\UserManagement\Entities\User::find($copy->customer_id);
        $store = $copy->store;
        $quote = ['items' => $model->items->map(fn($l) => $l->only(['store_item_id', 'name', 'unit_price', 'quantity', 'line_total']))->reverse()->values()->all()];
        $input = ['receiver_phone' => $copy->receiver_phone, 'drop_latitude' => $copy->drop_latitude, 'drop_longitude' => $copy->drop_longitude];
        $same = call($orders, 'justPlaced', [$customer, $store, $copy->fulfilment, $quote, $input]);
        check('same basket again: the order already sent', (string)$same?->id === (string)$copy->id);
        $more = $quote;
        $more['items'][0]['quantity'] += 1;
        check('a changed quantity is a new order', call($orders, 'justPlaced', [$customer, $store, $copy->fulfilment, $more, $input]) === null);
        check('another way to get it is a new order', call($orders, 'justPlaced', [$customer, $store, $copy->fulfilment === 'pickup' ? 'delivery' : 'pickup', $quote, $input]) === null);
        StoreOrder::whereKey($copy->id)->update(['placed_at' => now()->subMinutes(3)]);
        check('the same basket three minutes later is a new order', call($orders, 'justPlaced', [$customer, $store, $copy->fulfilment, $quote, $input]) === null);
    }

    /* ---------------- The other guards: their queries run on this database */
    $user = Modules\UserManagement\Entities\User::first();
    $shop = new Modules\MarketManagement\Entities\MarketShop();
    $shop->id = (string)Str::uuid();
    try {
        $r = call(app(Modules\MarketManagement\Service\MarketOrderService::class), 'justPlaced', [$user, $shop, [['item' => 'ABC', 'qty' => 1]]]);
        check('Market order guard runs', $r === null);
    } catch (Throwable $t) {
        check('Market order guard runs', false, $t->getMessage());
    }
    try {
        $n = Modules\MarketManagement\Entities\MarketBooking::where('client_id', $user->id)->where('item_id', 'x')
            ->where('kind', Modules\MarketManagement\Entities\MarketBooking::KIND_BOOKING)->where('starts_at', now())
            ->whereIn('status', [Modules\MarketManagement\Entities\MarketBooking::REQUESTED, Modules\MarketManagement\Entities\MarketBooking::CONFIRMED])->count();
        check('Market booking guard query runs', $n === 0);
        $n = Modules\MarketManagement\Entities\MarketMessage::where('conversation_id', 'x')->where('sender_id', $user->id)->where('type', 'text')
            ->where('body', 'hi')->where('created_at', '>=', now()->subSeconds(10))->count();
        check('Market chat guard query runs', $n === 0);
        $n = Modules\ChattingManagement\Entities\ChannelConversation::where('channel_id', 'x')->where('user_id', $user->id)
            ->where('message', 'hi')->where('created_at', '>=', now()->subSeconds(10))->count();
        check('trip chat guard query runs', $n === 0);
        $n = $shop->items()->where('title', 'x')->where('created_at', '>=', now()->subMinute())
            ->whereNotIn('status', [Modules\MarketManagement\Entities\MarketItem::REMOVED])->count();
        check('Market post guard query runs', $n === 0);
        $n = Modules\TripManagement\Entities\TripRequest::where('customer_id', $user->id)
            ->whereIn('current_status', [PENDING, ACCEPTED, OUT_FOR_PICKUP, ONGOING])->where('created_at', '>', now()->subSeconds(90))->count();
        check('ride duplicate query runs', $n >= 0);
    } catch (Throwable $t) {
        check('guard queries run', false, $t->getMessage());
    }
} finally {
    DB::rollBack();
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
