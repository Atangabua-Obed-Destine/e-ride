<?php
/*
 * The Mobile Money fee of a bus ticket: on top of the fare by default, or paid by the agency when
 * the setting says so. Checks what Fapshi is asked, the passenger's screens, a second payment that
 * goes back, and that the agency's books never count what the passenger paid as its own charge.
 *
 * Run: php tests/Ledger/bus_fee_test.php. Everything is rolled back; Fapshi is faked.
 */
require __DIR__ . '/../BusAccounting/_boot.php';

use App\Ledger\Services\PostingRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\BusManagement\Entities\{BusAgency, BusBooking, BusDeparture, BusDestination, BusDropPoint, BusMoneyMove, BusPayment};
use Modules\BusManagement\Lib\BusSettings;
use Modules\BusManagement\Service\BusPaymentService;
use Modules\BusManagement\Transformers\BusPresenter;

$pass = 0; $fail = 0;
$ok = function ($c, $label, $detail = null) use (&$pass, &$fail) {
    $c ? $pass++ : $fail++;
    echo ($c ? 'PASS ' : 'FAIL ') . $label . ($c || $detail === null ? '' : ' ' . json_encode($detail)) . "\n";
};

$fapshi = [];
Http::fake(function ($request) use (&$fapshi) {
    if (str_contains($request->url(), '/initiate-pay')) {
        $id = 'BT' . strtoupper(Str::random(8));
        $fapshi[$id] = ['transId' => $id, 'status' => 'CREATED', 'amount' => $request['amount'], 'externalId' => $request['externalId']];
        return Http::response(['link' => 'https://checkout.test/' . $id, 'transId' => $id], 200);
    }
    if (preg_match('#/payment-status/([^/?]+)#', $request->url(), $m)) {
        return Http::response($fapshi[$m[1]] ?? ['message' => 'not found'], isset($fapshi[$m[1]]) ? 200 : 404);
    }
    return Http::response([], 200);
});

DB::beginTransaction();
try {
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    DB::table('business_settings')->whereIn('key_name', ['bus_fee_payer', 'bus_fee_percent'])->delete();
    $set = function (string $key, $value) {
        updateBusinessSetting(keyName: $key, settingType: BusSettings::TYPE, value: $value);
        cache()->flush();
    };
    cache()->flush();
    $rider = accTestUser('Fee Passenger', 'customer');
    BusAgency::forceCreate(['id' => (string)Str::uuid(), 'name' => 'Fee Test Lines', 'slug' => 'fee-test-' . Str::lower(Str::random(5)), 'origin_city' => 'Bamenda', 'status' => 'live',
        'webhook_code' => Str::lower(Str::random(16)), 'rules' => [], 'commission_counter_pct' => 3, 'commission_app_pct' => 5]);
    $agency = BusAgency::where('name', 'Fee Test Lines')->first();
    $agency->fapshi = ['api_user' => 'test-user', 'api_key' => 'FAK_TEST_' . Str::random(20), 'webhook_secret' => null, 'mode' => 'test'];
    $agency->fapshi_ok_at = now();
    $agency->save();
    BusDestination::forceCreate(['agency_id' => $agency->id, 'city' => 'Yaounde', 'active' => true, 'duration_minutes' => 360]);
    $dest = BusDestination::where('agency_id', $agency->id)->first();
    BusDropPoint::forceCreate(['destination_id' => $dest->id, 'name' => 'Main office', 'fare_classic' => 5000, 'active' => true, 'sort' => 1]);
    BusDeparture::forceCreate(['agency_id' => $agency->id, 'destination_id' => $dest->id, 'class' => 'classic', 'kind' => 'fixed', 'date' => today()->addDay()->toDateString(), 'time' => '10:00:00',
        'seat_plan' => ['seats' => array_map('strval', range(1, 10))], 'capacity' => 10, 'status' => 'scheduled']);
    $departure = BusDeparture::where('agency_id', $agency->id)->first();
    $booking = function () use ($agency, $departure, $rider) {
        $code = 'FEE' . strtoupper(Str::random(5));
        BusBooking::create(['code' => $code, 'agency_id' => $agency->id, 'departure_id' => $departure->id, 'customer_id' => $rider->id, 'source' => 'app', 'status' => BusBooking::ACCEPTED,
            'accepted_at' => now(), 'pay_by' => now()->addMinutes(20), 'amount' => 5000, 'commission_pct' => 5, 'commission' => 0, 'phone' => $rider->phone]);
        return BusBooking::where('code', $code)->first();
    };
    $fee = fn($move) => \App\Ledger\Ledger::forBusiness(1, fn() => app(PostingRules::class)->fee($move));
    $svc = app(BusPaymentService::class);
    $pay = function (BusPayment $p) use (&$fapshi, $svc) {
        $fapshi[$p->trans_id] = ['status' => 'SUCCESSFUL', 'medium' => 'mobile money', 'revenue' => (int)floor($p->amount * 0.97)] + $fapshi[$p->trans_id];
        return $svc->sync($p->fresh());
    };

    // ---- 1. By default the passenger pays it on top.
    $ok(BusSettings::all()['fee_payer'] === 'customer' && BusSettings::payFee(5000) === 155, 'default: the passenger, 155 on a 5,000 ticket', BusSettings::payFee(5000));
    $b = $booking();
    $ok(BusPresenter::booking($b)['mobile_money_fee'] === 155, 'the app is told the fee before paying');
    $r = $svc->start($b);
    $p = BusPayment::where('booking_id', $b->id)->first();
    $ok(isset($r['link']) && $p->amount === 5155 && $p->fee === 155 && $fapshi[$p->trans_id]['amount'] === 5155, 'Fapshi is asked 5,155', [$r, $p?->only('amount', 'fee')]);
    $ok($pay($p) === BusPayment::SUCCESSFUL && $b->fresh()->status === BusBooking::PAID, 'paid', $p->fresh()->only('status', 'failure_reason'));
    $ok((float)$b->fresh()->amount === 5000.0 && (float)$b->fresh()->commission === 250.0, 'the ticket stays 5,000, and E-Ride\'s percentage is of the ticket only', $b->fresh()->only('amount', 'commission'));
    $sale = BusMoneyMove::where('booking_id', $b->id)->where('kind', BusMoneyMove::SALE)->first();
    $ok($sale && (float)$sale->amount === 5000.0 && $fee($sale) === null, 'the books: 5,000 of ticket and no charge for the agency', $sale?->only('amount', 'method'));

    // ---- 2. The same booking paid a second time: the fare comes back, Fapshi keeps its fee.
    BusPayment::create(['booking_id' => $b->id, 'agency_id' => $agency->id, 'environment' => 'sandbox', 'external_id' => 'bus-' . $b->code . '-9', 'trans_id' => 'BTSECOND1', 'amount' => 5155, 'fee' => 155,
        'status' => BusPayment::PENDING, 'initiated_at' => now()]);
    $fapshi['BTSECOND1'] = ['transId' => 'BTSECOND1', 'amount' => 5155, 'externalId' => 'bus-' . $b->code . '-9'];
    $pay(BusPayment::where('trans_id', 'BTSECOND1')->first());
    $ok((float)$b->fresh()->refund_owed === 5000.0 && $b->fresh()->refund_status === 'due', 'paid twice: the agency gives back the 5,000', $b->fresh()->only('refund_owed', 'refund_status'));

    // ---- 3. The agency pays it, when the setting says so.
    $set('bus_fee_payer', 'agency');
    $b2 = $booking();
    $svc->start($b2);
    $p2 = BusPayment::where('booking_id', $b2->id)->first();
    $ok(BusPresenter::booking($b2)['mobile_money_fee'] === 0 && $p2->amount === 5000 && $p2->fee === 0, 'the agency pays: the passenger is asked 5,000', $p2->only('amount', 'fee'));
    $pay($p2);
    $sale = BusMoneyMove::where('booking_id', $b2->id)->where('kind', BusMoneyMove::SALE)->first();
    $ok($sale && $fee($sale) === 150.0, 'and its books show the 150 Fapshi took', $sale ? $fee($sale) : null);

    // ---- 4. The setting changes between the first tap and the second: a new page with the right amount.
    $b3 = $booking();
    $svc->start($b3);
    $set('bus_fee_payer', 'customer');
    $svc->start($b3->fresh());
    $ok(BusPayment::where('booking_id', $b3->id)->latest('id')->first()->amount === 5155, 'a changed setting makes a new payment page');
    $set('bus_fee_percent', 0);
    $ok(BusSettings::payFee(5000) === 0, 'percentage 0: nothing is added');
} catch (Throwable $e) {
    $ok(false, 'no exception: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
