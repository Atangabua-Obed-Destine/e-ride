<?php
/*
 * The technology partner's monthly revenue share (RevenueShareService).
 * Everything runs in one transaction that is rolled back, in a far-future month (March 2030),
 * so real data never mixes in. Needs two trips in the database (any).
 * Run from anywhere: php tests/RevenueShare/revenue_share_test.php
 */
putenv('CACHE_DRIVER=array');
putenv('CACHE_STORE=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
$_ENV['CACHE_STORE'] = $_SERVER['CACHE_STORE'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'broadcasting.default' => 'null']);

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\TransactionManagement\Entities\RevenueShareLine;
use Modules\TransactionManagement\Entities\RevenueShareStatement;
use Modules\TransactionManagement\Lib\RevenueShareSettings;
use Modules\TransactionManagement\Service\RevenueShareService;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail) . ']' : '') . "\n";
}
function near($a, $b): bool { return abs((float)$a - (float)$b) < 0.001; }

DB::beginTransaction();
try {
    $svc = app(RevenueShareService::class);
    $admin = $svc->adminId();
    check('an admin user exists', (bool)$admin);
    [$tripA, $tripB] = DB::table('trip_requests')->orderBy('created_at')->limit(2)->pluck('id')->all() + [null, null];
    check('two trips to work with', $tripA && $tripB);

    DB::table('revenue_share_lines')->delete();
    DB::table('revenue_share_statements')->delete();

    RevenueShareSettings::save([
        'status' => '1', 'partner_name' => 'I-NNOVA', 'launch_date' => null, 'pilot_months' => 12,
        'transport_pilot_percent' => 10, 'transport_percent' => 15, 'services_percent' => 30, 'bus_percent' => 60,
        'statement_day' => 1, 'flag_day' => 7, 'pay_day' => 10,
    ]);

    // Trip A: a ride, commission 220 with VAT 20 (E-Ride earns 200). Trip B: a parcel, 110 with VAT 10.
    DB::table('trip_requests')->where('id', $tripA)->update(['type' => 'ride_request', 'ride_request_type' => 'regular', 'is_move' => 0, 'is_health_ride' => 0, 'payment_method' => 'cash']);
    DB::table('trip_requests')->where('id', $tripB)->update(['type' => 'parcel', 'ride_request_type' => 'regular', 'is_move' => 0, 'is_health_ride' => 0, 'payment_method' => 'digital']);
    foreach ([[$tripA, 220, 20], [$tripB, 110, 10]] as [$t, $c, $v]) {
        DB::table('trip_request_fees')->updateOrInsert(['trip_request_id' => $t], ['admin_commission' => $c, 'vat_tax' => $v, 'created_at' => now(), 'updated_at' => now()]);
    }
    $tx = function (string $attribute, ?string $attributeId, float $credit, string $at, ?string $user = null) use ($admin) {
        DB::table('transactions')->insert([
            'id' => (string)Str::uuid(), 'attribute' => $attribute, 'attribute_id' => $attributeId, 'credit' => $credit, 'debit' => 0,
            'balance' => 0, 'user_id' => $user ?? $admin, 'account' => 'received_balance', 'created_at' => $at, 'updated_at' => $at,
        ]);
    };
    $tx('admin_commission', $tripA, 220, '2030-03-10 10:00:00');
    $tx('driver_earning', $tripA, 50, '2030-03-10 10:00:00');       // a coupon E-Ride pays: not deducted
    $tx('admin_commission', $tripB, 110, '2030-03-12 11:00:00');
    $tx('booking_fee', $tripA, 500, '2030-03-11 09:00:00');
    $tx('listing_reservation_fee', (string)Str::uuid(), 1000, '2030-03-20 12:00:00');
    $tx('parcel_cancel_payment_reverse', $tripB, 120, '2030-03-25 08:00:00', DB::table('trip_requests')->where('id', $tripB)->value('customer_id'));
    $tx('admin_commission', $tripA, 220, '2030-04-02 10:00:00');    // a second commission row in April: never counted twice
    DB::table('payment_requests')->insert([
        'id' => (string)Str::uuid(), 'payment_amount' => 121, 'attribute' => 'order', 'attribute_id' => $tripB, 'is_paid' => 1,
        'transaction_id' => 'FAPSHI-TEST-1', 'payment_method' => 'fapshi', 'hook' => 'tripRequestUpdate', 'currency_code' => 'XAF',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $bus = DB::table('bus_statements')->value('id');
    if ($bus) {
        DB::table('bus_statements')->where('id', $bus)->update(['status' => 'paid', 'total' => 1100, 'paid_at' => '2030-03-15 14:00:00', 'reference' => 'AGENCY-REF']);
    }

    // March, no launch date yet: rides, parcels and deliveries at the pilot rate (10%).
    $march = $svc->generate(Carbon::parse('2030-03-01'));
    $lines = $march->lines()->get()->keyBy('kind');
    check('draft for March 2030', $march->status === RevenueShareStatement::DRAFT);
    check('ride: E-Ride earned 200 (VAT out), 10% = 20', near($lines['ride']->base ?? 0, 200) && near($lines['ride']->partner_amount ?? 0, 20), $lines['ride'] ?? null);
    check('parcel: 100, 10 to the partner, Fapshi reference', near($lines['parcel']->base ?? 0, 100) && ($lines['parcel']->payment_ref ?? null) === 'FAPSHI-TEST-1' && ($lines['parcel']->method ?? null) === 'fapshi', $lines['parcel'] ?? null);
    check('booking fee 500 counts as transport, 50', near($lines['booking_fee']->partner_amount ?? 0, 50) && ($lines['booking_fee']->service ?? null) === 'transport');
    check('Homes fee 1000 is another service at 30% = 300', near($lines['listing_reservation_fee']->partner_amount ?? 0, 300) && ($lines['listing_reservation_fee']->service ?? null) === 'services');
    check('refunded parcel takes its 100 off (-10)', near($lines['refund']->base ?? 0, -100) && near($lines['refund']->partner_amount ?? 0, -10));
    if ($bus) {
        check('paid bus statement 1100 at 60% = 660', near($lines['bus_charge']->partner_amount ?? 0, 660) && ($lines['bus_charge']->payment_ref ?? null) === 'AGENCY-REF');
    }
    $expBase = 200 + 100 + 500 + 1000 - 100 + ($bus ? 1100 : 0);
    $expPartner = 20 + 10 + 50 + 300 - 10 + ($bus ? 660 : 0);
    check("totals: earned $expBase, partner $expPartner, payable the same", near($march->base_total, $expBase) && near($march->partner_total, $expPartner) && near($march->payable, $expPartner), $march->only('base_total', 'partner_total', 'payable'));
    check('the coupon E-Ride pays is not deducted', !$march->lines()->where('kind', 'driver_earning')->exists());

    // A test account (training, the closed test): its trips and fees never count.
    $testCustomer = DB::table('trip_requests')->where('id', $tripA)->value('customer_id');
    \Modules\UserManagement\Lib\TestAccounts::set($testCustomer, true);
    $kinds = $svc->preview(Carbon::parse('2030-03-01'))->pluck('kind')->all();
    check('a test customer: the ride and its booking fee are left out', !in_array('ride', $kinds) && !in_array('booking_fee', $kinds)
        && (in_array('parcel', $kinds) === (DB::table('trip_requests')->where('id', $tripB)->value('customer_id') !== $testCustomer)), $kinds);
    \Modules\UserManagement\Lib\TestAccounts::set($testCustomer, false);
    $kinds = $svc->preview(Carbon::parse('2030-03-01'))->pluck('kind')->all();
    check('back to a normal account: they count again', in_array('ride', $kinds) && in_array('booking_fee', $kinds));

    // Rebuilding the draft gives the same lines; the launch date moves the transport rate.
    $again = $svc->generate(Carbon::parse('2030-03-01'));
    check('rebuilding the draft: same number of lines', $again->lines()->count() === $march->lines()->count());
    RevenueShareSettings::save(['launch_date' => '2028-01-01']);
    $after = $svc->generate(Carbon::parse('2030-03-01'));
    $expAfter = 30 + 15 + 75 + 300 - 15 + ($bus ? 660 : 0);
    check("after the pilot (launch 2028, 12 months) transport is 15%: partner $expAfter", near($after->partner_total, $expAfter), $after->partner_total);
    check('the pilot rate applies before the pilot ends', RevenueShareSettings::transportPercent(Carbon::parse('2028-06-01')) == 10.0 && RevenueShareSettings::transportPercent(Carbon::parse('2029-01-01')) == 15.0);

    // The 1st of April: the scheduler issues March.
    Carbon::setTestNow('2030-04-01 00:40:00');
    $issued = $svc->tick();
    check('tick issues March on the statement day', $issued && $issued->status === RevenueShareStatement::ISSUED && $issued->flag_until->toDateString() === '2030-04-07' && $issued->due_on->toDateString() === '2030-04-10', $issued?->only('status', 'flag_until', 'due_on'));
    check('tick again: nothing more', $svc->tick() === null);
    $before = $issued->lines()->count();
    $svc->generate(Carbon::parse('2030-03-01'));
    check('an issued statement never changes', $issued->fresh()->lines()->count() === $before);

    // E-Ride flags two lines; one is upheld (removed), the other answered after payment.
    Carbon::setTestNow('2030-04-05 10:00:00');
    $ride = $issued->lines()->where('kind', 'ride')->first();
    $svc->flag($ride, 'Trip was a test', $admin);
    $held = 30;
    if ($bus) {
        $svc->flag($issued->lines()->where('kind', 'bus_charge')->first(), 'Agency says it paid less', $admin);
        $held += 660;
    }
    $s = $issued->fresh();
    check("flagged lines are held back ($held)", near($s->held_total, $held) && near($s->payable, $expAfter - $held), $s->only('held_total', 'payable'));
    try { $svc->flag($ride->fresh(), 'again', $admin); check('a line cannot be flagged twice', false); } catch (ValidationException) { check('a line cannot be flagged twice', true); }
    $svc->answer($ride->fresh(), true, 'Confirmed: test trip', $admin);
    $s = $issued->fresh();
    check('upheld: the ride line comes off (earned -200, partner -30)', near($s->base_total, $expBase - 200) && near($s->partner_total, $expAfter - 30) && near($s->payable, $expAfter - $held), $s->only('base_total', 'partner_total', 'payable'));

    $svc->markPaid($s, $s->payable, 'MOMO-123', '2030-04-09', $admin);
    check('marked paid', $s->fresh()->status === RevenueShareStatement::PAID && $s->fresh()->paid_reference === 'MOMO-123');

    Carbon::setTestNow('2030-04-08 10:00:00');
    try { $svc->flag($issued->lines()->where('kind', 'booking_fee')->first(), 'late', $admin); check('no flag after the flag day', false); } catch (ValidationException) { check('no flag after the flag day', true); }

    if ($bus) {
        $svc->answer($issued->lines()->where('kind', 'bus_charge')->first(), false, 'Fapshi shows the full amount', $admin);
    }
    // April: the second commission row of trip A is not counted again; a dismissed flag is carried.
    $april = $svc->generate(Carbon::parse('2030-04-01'));
    $aprilLines = $april->lines()->get();
    check('April does not count trip A twice', $aprilLines->where('source_id', $tripA)->where('source_type', 'trip')->isEmpty());
    if ($bus) {
        check('the bus line checked after payment is paid in April (660)', $aprilLines->where('kind', 'carried')->count() === 1 && near($april->payable, 660), $april->only('payable'));
    }
    $adj = $svc->addAdjustment($april, 'transport', -1000, 'Fapshi withdrawal charges (agreed)', $admin);
    check('an adjustment of -1000 transport takes 150 off the partner', near($adj->partner_amount, -150) && near($april->fresh()->payable, ($bus ? 660 : 0) - 150));
    $svc->generate(Carbon::parse('2030-04-01'));
    check('rebuilding keeps the adjustment', $april->fresh()->lines()->where('source_type', 'manual')->count() === 1);
    $svc->removeAdjustment($adj->fresh());
    check('adjustment removed', near($april->fresh()->payable, $bus ? 660 : 0));
    check('a second April build carries the bus line once only', $svc->generate(Carbon::parse('2030-04-01'))->lines()->where('kind', 'carried')->count() === ($bus ? 1 : 0));

    // E-Ride's part of food and shop orders: counted only when switched on, at its own percentage.
    $eater = DB::table('trip_requests')->where('id', $tripA)->value('customer_id');
    $order = DB::table('store_orders')->value('id');
    if ($order) {
        DB::table('store_orders')->where('id', $order)->update(['status' => 'delivered', 'commission' => 700, 'delivered_at' => '2030-08-05 12:00:00', 'customer_id' => $eater]);
        $food = fn(string $month) => $svc->generate(Carbon::parse($month))->lines()->where('service', 'food')->get();
        RevenueShareSettings::save(['food_counts' => '0']);
        check('food orders are not in the share by default', $food('2030-08-01')->isEmpty());
        RevenueShareSettings::save(['food_counts' => '1', 'food_percent' => 25]);
        $l = $food('2030-08-01');
        check('switched on: 25% of the 700 E-Ride kept', $l->count() === 1 && $l[0]->kind === 'food_commission' && near($l[0]->base, 700) && near($l[0]->partner_amount, 175), $l->toArray());
        check('the next month has nothing of it', $food('2030-09-01')->isEmpty());
        DB::table('store_orders')->where('id', $order)->update(['commission' => 500]);
        RevenueShareStatement::whereDate('month', '2030-08-01')->update(['status' => RevenueShareStatement::ISSUED]);
        RevenueShareSettings::save(['food_percent' => 40]);
        $l = $food('2030-09-01');
        check('a refund after the statement: its 200 comes off, at the 25% of then', $l->count() === 1 && $l[0]->kind === 'food_refund' && near($l[0]->base, -200) && near($l[0]->partner_amount, -50), $l->toArray());
    } else {
        echo "  (no store order here: the food checks are skipped)\n";
    }

    // Switched off: the scheduler issues nothing.
    RevenueShareSettings::save(['status' => '0']);
    Carbon::setTestNow('2030-05-01 00:40:00');
    check('switched off: no statement issued', $svc->tick() === null && $april->fresh()->status === RevenueShareStatement::DRAFT);

    // The pages render.
    Carbon::setTestNow();
    view()->share('errors', new \Illuminate\Support\ViewErrorBag());
    auth()->loginUsingId($admin);
    $stmt = $issued->fresh();
    $html = view('transactionmanagement::admin.revenue-share.show', [
        'statement' => $stmt, 'lines' => $stmt->lines()->orderBy('earned_at')->paginate(100),
        'byService' => RevenueShareService::byService($stmt->lines()->get()), 'openFlags' => 0,
        'settings' => RevenueShareSettings::all(), 'canIssue' => false,
    ])->render();
    check('the statement page renders', str_contains($html, 'I-NNOVA') && str_contains($html, 'MOMO-123'));
    $html = view('transactionmanagement::admin.revenue-share.index', [
        'settings' => RevenueShareSettings::all(), 'pilotEnds' => RevenueShareSettings::pilotEnds(), 'month' => now()->startOfMonth(),
        'preview' => RevenueShareService::byService($svc->preview(now())), 'previewCount' => 0,
        'statements' => RevenueShareStatement::orderByDesc('month')->paginate(24),
    ])->render();
    check('the main page renders', str_contains($html, 'Revenue share') && str_contains($html, 'Agreement'));
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    Carbon::setTestNow();
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
