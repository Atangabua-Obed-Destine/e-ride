<?php
/*
 * The deposit is always the deposit: it is the least a ride costs (shown before booking, and at the
 * end), it stays on the booking and goes to the next driver when the driver cancels (rides and
 * parcels). No ride in the end: E-Ride holds it, the customer asks for it, staff decide, and nothing
 * goes back, nor to the driver, by itself.
 * Through the real app requests, wallet switched off as on production. Rolled back.
 *   php tests/Rides/deposit_rule_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Modules\Gateways\Entities\PaymentRequest;
use Modules\TripManagement\Entities\DepositCase;
use Modules\TripManagement\Entities\MoneyBack;
use Modules\TripManagement\Entities\TripDeposit;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Service\DepositCases;
use Modules\TripManagement\Service\TripDepositService;
use Modules\UserManagement\Entities\UserAccount;

run(function () {
    // What waits for the money to be saved (the messages) runs when E-Ride's own transaction ends, not the test's.
    $manager = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::connection()->getName()]);
    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
    $manager->begin(DB::connection()->getName(), 1);
    $km = 0.8;
    Http::fake(function () use (&$km) {
        return Http::response(['routes' => [['distanceMeters' => (int)($km * 1000), 'duration' => '180s', 'staticDuration' => '180s', 'polyline' => ['encodedPolyline' => 'x']]], 'access_token' => 't', 'expires_in' => 3600], 200);
    });
    onlyTestZones();
    DB::table('cities')->delete();
    $set = function (string $key, $value, string $type = TRIP_SETTINGS) {
        DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => $type])->update(['value' => json_encode((string)$value)])
            || DB::table('business_settings')->where(['key_name' => $key, 'settings_type' => $type])->exists() || DB::table('business_settings')->insert(['id' => (string)Str::uuid(), 'key_name' => $key, 'settings_type' => $type, 'value' => json_encode((string)$value)]);
        \App\Lib\BusinessSettingCache::flush();
        Illuminate\Support\Facades\Cache::flush();
    };
    foreach (['booking_deposit_status' => 1, 'payment_wallet_status' => 0, 'payment_cash_status' => 0, 'smart_rebooking' => 0, 'booking_deposit_free_cancel_seconds' => 0, 'booking_deposit_admin_share_percent' => 10] as $k => $v) {
        $set($k, $v);
    }
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    Modules\ZoneManagement\Lib\CityList::seed();
    $fare = price($zone, 100, 100);
    $fare->update(['booking_deposit' => 500]);
    DB::table('zone_wise_default_trip_fares')->where('zone_id', $zone->id)->update(['booking_deposit' => 500]);
    $vat = (float)(get_cache('vat_percent') ?? 0);
    $commission = (float)(get_cache('trip_commission') ?? 0);
    $deposits = app(TripDepositService::class);
    $wallet = fn($u) => (float)UserAccount::where('user_id', $u->id)->value('wallet_balance');
    $rider = person('Ngwe', 'customer', ['fcm_token' => 'tok-rider']);
    $first = driverAt('First', 5.961, 10.151);
    $second = driverAt('Second', 5.962, 10.152);
    $from = [5.96, 10.15];
    $to = [5.966, 10.155];
    $ends = ['pickup_coordinates' => json_encode($from), 'destination_coordinates' => json_encode($to), 'pickup_address' => 'A', 'destination_address' => 'B', 'type' => 'ride_request', 'ride_request_type' => 'regular'];
    $estimate = fn(array $more = []) => api('POST', '/api/customer/ride/get-estimated-fare', $more + $ends, $rider);
    $book = function (array $more = []) use ($ends, $from, $rider, $estimate, $fare, $zone) {
        [, $e] = $estimate($more);
        [$code, $b] = api('POST', '/api/customer/ride/create', $more + $ends + ['customer_coordinates' => json_encode($from), 'customer_request_coordinates' => json_encode($from), 'estimated_distance' => '1', 'estimated_time' => '3',
            'estimated_fare' => $e['data'][0]['estimated_fare'] ?? $e['data']['estimated_fare'] ?? 0, 'actual_fare' => $e['data'][0]['estimated_fare'] ?? $e['data']['estimated_fare'] ?? 0, 'payment_method' => 'fapshi', 'bid' => 0, 'zone_id' => $zone->id] + (($more['type'] ?? '') === 'parcel' ? [] : ['vehicle_category_id' => $fare->vehicle_category_id]), $rider);
        app()->terminate();
        if ($code !== 200) {
            check('booked', false, $b);
        }
        return TripRequest::find($b['data']['id'] ?? null);
    };
    $take = fn(TripRequest $t, $driver) => api('POST', '/api/driver/ride/trip-action', ['trip_request_id' => $t->id, 'action' => 'accepted'], $driver->fresh());
    $pay = function (TripRequest $t) {
        $d = TripDeposit::where('trip_request_id', $t->id)->first();
        $d?->forceFill(['status' => TripDeposit::PAID, 'payment_method' => 'fapshi', 'paid_at' => now()->subMinutes(5)])->save();
        return $d?->fresh();
    };
    $driverCancels = function (TripRequest $t, $driver) {
        $answer = api('PUT', '/api/driver/ride/update-status', ['trip_request_id' => $t->id, 'status' => 'cancelled', 'cancel_reason' => 'The pickup is too far'], $driver->fresh());
        app()->terminate();
        return $answer;
    };
    // What the customer was told since the last time it was asked.
    $seen = 0;
    $told = function () use ($rider, &$seen) {
        app()->terminate();
        $rows = DB::table('app_notifications')->where('user_id', $rider->id)->where('id', '>', $seen)->orderBy('id')->get(['id', 'title', 'description']);
        $seen = max($seen, (int)$rows->max('id'));
        return $rows->map(fn($r) => $r->title . ' | ' . $r->description)->all();
    };
    $of = fn(TripRequest $t) => TripDeposit::where('trip_request_id', $t->id)->first();
    $todo = function (string $key) {
        Illuminate\Support\Facades\Cache::flush(); // counted once a minute, and once per request
        (new ReflectionProperty(Modules\AdminModule\Lib\BusinessPulse::class, 'memo'))->setValue(null, []);
        return Modules\AdminModule\Lib\BusinessPulse::attentionCount($key);
    };

    /* ---------------------------------------------------------------- the least a ride costs */
    [$code, $b] = $estimate();
    $e = $b['data'][0] ?? [];
    check('a short ride is shown at the deposit, and says it is the minimum', $code === 200 && (float)$e['estimated_fare'] === 500.0 && (float)$e['discount_fare'] === 500.0 && $e['is_minimum'] === true && (float)$e['minimum_fare'] === 500.0, $e ?: $b);
    $km = 12;
    [, $b] = $estimate();
    check('a longer one keeps its own price', (float)$b['data'][0]['estimated_fare'] > 1000 && $b['data'][0]['is_minimum'] === false, $b['data'][0] ?? $b);
    $km = 0.8;
    $trip = $book();
    check('booked at the deposit, whatever the phone says', $trip && (float)$trip->estimated_fare === 500.0, $trip?->estimated_fare);
    [$code, $b] = $take($trip, $first);
    check('the driver takes it, the deposit is asked', $code === 200 && $of($trip)?->status === TripDeposit::AWAITING && $of($trip)->amount == 500, $b);
    $pay($trip);
    $trip->refresh()->update(['current_status' => COMPLETED]);
    $c = $trip->coordinate()->first();
    $c->drop_coordinates = new Point($to[0], $to[1]);
    $c->save();
    $trip->tripStatus()->update([ONGOING => now()->subMinutes(5), COMPLETED => now()]);
    [$code, $b] = api('GET', '/api/customer/ride/final-fare', ['trip_request_id' => $trip->id], $rider);
    $trip = $trip->fresh(['fee']);
    $d = $of($trip);
    check('at the end it costs the deposit and is settled', $code === 200 && $trip->payment_status === PAID && abs($trip->paid_fare - 500) < 0.01 && $d->status === TripDeposit::APPLIED && $d->applied_amount == 500 && $d->refunded_amount == 0, [$trip->paid_fare, $trip->payment_status, $d->toArray()]);
    $net = 500 / (1 + $vat / 100);
    check('VAT and commission are those of 500, the driver has the rest', abs($trip->fee->vat_tax - (500 - $net)) < 0.02 && abs($trip->fee->admin_commission - ($net * $commission / 100 + 500 - $net)) < 0.02, [$trip->fee->vat_tax, $trip->fee->admin_commission]);
    check('the driver earned that', abs((float)UserAccount::where('user_id', $first->id)->value('receivable_balance') - (500 - $trip->fee->admin_commission)) < 0.02, UserAccount::where('user_id', $first->id)->value('receivable_balance'));
    check('nothing in a wallet, nothing to send back', $wallet($rider) == 0 && MoneyBack::count() === 0);
    [, $b] = api('GET', '/api/customer/ride/deposit/' . $trip->id, [], $rider);
    check('the app can say why', $b['data']['deposit']['is_minimum'] === true && $b['data']['deposit']['minimum_added'] > 0, $b['data']['deposit'] ?? $b);
    api('GET', '/api/customer/ride/final-fare', ['trip_request_id' => $trip->id], $rider);
    check('asked again: nothing is added twice', abs($trip->fresh()->paid_fare - 500) < 0.01 && abs((float)UserAccount::where('user_id', $first->id)->value('receivable_balance') - (500 - $trip->fee->admin_commission)) < 0.02);

    /* ---------------------------------------------------------------- the driver cancels: the next one */
    DB::table('driver_details')->whereIn('user_id', [$first->id, $second->id])->update(['availability_status' => 'available', 'ride_count' => 0]);
    $trip = $book();
    $take($trip, $first);
    $pay($trip);
    $told();
    [$code, $b] = $driverCancels($trip, $first);
    $pushes = $told();
    $next = TripRequest::where('customer_id', $rider->id)->where('current_status', PENDING)->latest()->first();
    check('the driver cancels: the ride is offered again, at the same price', $code === 200 && $next && $next->id !== $trip->id && (float)$next->estimated_fare === (float)$trip->estimated_fare, $b);
    check('the paid deposit went with it', $of($trip) === null && $of($next)?->status === TripDeposit::PAID && $of($next)->driver_id === null, $of($next)?->toArray());
    [, $b] = api('GET', '/api/customer/ride/details/' . $trip->id, [], $rider);
    check('a phone that missed the news finds the new trip', ($b['data']['new_trip_id'] ?? null) === $next->id && ($b['data']['current_status'] ?? '') === CANCELLED, [$b['data']['new_trip_id'] ?? null, $next->id]);
    check('no money moved', $wallet($rider) == 0 && MoneyBack::count() === 0);
    check('the customer is told, with the deposit', (bool)array_filter($pushes, fn($p) => str_contains($p, 'Your driver cancelled') && str_contains($p, 'deposit stays')), $pushes);
    check('the driver who left is not asked again', DB::table('rejected_driver_requests')->where('trip_request_id', $next->id)->where('user_id', $first->id)->exists());
    check('the new driver may set off at once: nothing to pay again', $take($next, $second)[0] === 200 && !$deposits->blocksStart($next->fresh()) && $of($next)->driver_id === $second->id && $of($next)->status === TripDeposit::PAID);
    $d = $of($next);
    $d->timestamps = false;
    $d->forceFill(['created_at' => now()->subHours(2)])->save();
    $terms = $deposits->cancelTerms($d->fresh(), $next->fresh(['time', 'coordinate', 'tripStatus']));
    check('an old deposit does not make the new driver late', $terms['free'] === false, $terms);

    /* ---------------------------------------------------------------- nobody else: E-Ride holds it, the customer asks */
    $driverCancels($next, $second);
    $last = TripRequest::where('customer_id', $rider->id)->where('current_status', PENDING)->latest()->first();
    check('a second driver cancels: again offered, deposit and all', $last && $of($last)?->status === TripDeposit::PAID);
    [, $b] = api('GET', '/api/customer/ride/deposit/' . $last->id, [], $rider);
    check('while looking: cancelling is not "free", but it is known that no driver has it', $b['data']['deposit']['cancel_is_free'] === false && $b['data']['deposit']['cancel_free_reason'] === 'no_driver_yet' && $b['data']['deposit']['back_to'] === 'momo' && $b['data']['deposit']['case'] === null, $b['data']['deposit']);
    DB::table('trip_requests')->where('id', $last->id)->update(['updated_at' => now()->subHours(1)]);
    $told();
    Artisan::call('trip-request:cancel');
    $pushes = $told();
    $d = $of($last);
    $case = DepositCase::where('deposit_id', $d->id)->first();
    check('no driver in time: cancelled, the deposit held, nothing sent', $last->fresh()->current_status === CANCELLED && $d->status === TripDeposit::HELD && $case?->situation === 'no_driver' && $case->status === 'open' && $case->asked_at === null && MoneyBack::count() === 0 && $wallet($rider) == 0, [$d->toArray(), $case?->toArray()]);
    check('one message, saying how to ask for it', count($pushes) === 1 && str_contains($pushes[0], 'ask for your') && !str_contains($pushes[0], 'sending'), $pushes);
    check('staff will know who had it before', ($case->facts['before']['driver_id'] ?? null) === $second->id && ($case->facts['before']['reason'] ?? '') === 'The pickup is too far' && isset($case->facts['paid_at'], $case->facts['closed_at']), $case->facts);
    Artisan::call('trip-request:cancel');
    check('once only', DepositCase::count() === 1);
    check('nobody has to look yet', $todo('deposit_cases') === 0);
    $askFor = fn(TripRequest $t, array $data, $as) => api('POST', '/api/customer/ride/deposit/' . $t->id . '/ask-back', $data, $as);
    [, $b] = api('GET', '/api/customer/ride/deposit/' . $last->id, [], $rider);
    $c = $b['data']['deposit']['case'] ?? [];
    check('the app can offer to ask, with the reasons', $b['data']['deposit']['status'] === 'held' && ($c['can_ask'] ?? null) === true && ($c['reasons'][0]['key'] ?? '') === 'no_ride' && ($c['reasons'][0]['label'] ?? '') !== '', $c);
    [, $b] = api('GET', '/api/customer/ride/deposit/' . $last->id, [], $rider, ['X-Localization' => 'fr']);
    check('in French too', ($b['data']['deposit']['case']['reasons'][0]['label'] ?? '') === "J'ai payé et je n'ai pas eu de course", $b['data']['deposit']['case']['reasons'] ?? $b);
    check('not somebody else', $askFor($last, ['reason' => 'no_ride'], person('Thief'))[0] === 403);
    check('a reason that does not fit is refused', $askFor($last, ['reason' => 'driver_late'], $rider)[0] === 403 && $case->fresh()->asked_at === null);
    check('"something else" needs words', $askFor($last, ['reason' => 'other'], $rider)[0] === 403);
    check('a wrong number is refused', $askFor($last, ['reason' => 'no_ride', 'phone' => '12'], $rider)[0] !== 200 && $case->fresh()->asked_at === null);
    [$code, $b] = $askFor($last, ['reason' => 'no_ride', 'comment' => 'I waited at the gate', 'phone' => '677 00 00 09'], $rider);
    $case->refresh();
    check('asked: kept, with the number', $code === 200 && $case->asked_at && $case->reason === 'no_ride' && $case->phone === '+237677000009' && $b['data']['deposit']['case']['can_ask'] === false && $b['data']['deposit']['case']['asked_at'], [$b, $case->toArray()]);
    check('nothing is sent before E-Ride decides', MoneyBack::count() === 0 && $of($last)->status === TripDeposit::HELD);
    [$code] = $askFor($last, ['reason' => 'other', 'comment' => 'again'], $rider);
    check('asked twice: the first one stands', $code === 200 && $case->fresh()->reason === 'no_ride');
    check('on the to-do list', $todo('deposit_cases') === 1);

    $staff = person('Boss', 'super-admin');
    $panel = function (...$request) {
        Auth::shouldUse('web'); // an app request before this one had made its own guard the default
        return admin(...$request);
    };
    $decide = fn(DepositCase $c, array $data) => $panel('PUT', '/admin/booking-deposit/cases/' . $c->id, $data, $staff);
    [$code, $html] = $panel('GET', '/admin/booking-deposit/cases', [], $staff);
    check('staff see what happened and what the customer says', $code === 200 && str_contains($html, 'I waited at the gate') && str_contains($html, 'No driver was found') && str_contains($html, 'Second'), $code);
    check('they are offered to give it back', app(DepositCases::class)->suggest($case) === [500.0, 0.0], app(DepositCases::class)->suggest($case));
    $decide($case, ['to_customer' => 600]);
    check('never more than was paid', $case->fresh()->status === 'open' && MoneyBack::count() === 0);
    $decide($case, ['to_customer' => 0, 'to_driver' => 100]);
    check('no driver to pay on this one', $case->fresh()->status === 'open');
    $decide($case, ['to_customer' => 0]);
    check('refused without a word to the customer: not accepted', $case->fresh()->status === 'open');
    $told();
    [$code] = $decide($case, ['to_customer' => 500]);
    $pushes = $told();
    $d = $of($last);
    $back = MoneyBack::where('trip_request_id', $last->id)->first();
    check('E-Ride agrees: to be sent, to the number the customer gave', $code === 302 && $case->fresh()->status === 'decided' && $d->status === TripDeposit::REFUNDED && $d->refunded_to === 'momo' && $back && $back->amount == 500 && $back->status === 'pending' && $back->phone === '+237677000009', [$d->toArray(), $back?->toArray()]);
    check('the customer is told, once', count($pushes) === 1 && str_contains($pushes[0], 'back by Mobile Money'), $pushes);
    $decide($case, ['to_customer' => 500]);
    check('decided once', MoneyBack::count() === 1);

    /* ---------------------------------------------------------------- the number, and staff */
    $number = fn(string $phone, $as) => api('PUT', '/api/customer/ride/deposit/' . $last->id . '/money-back', ['phone' => $phone], $as);
    check('the customer gives another number', $number('677 11 22 33', $rider)[0] === 200 && $back->fresh()->phone === '+237677112233', $back->fresh()->phone);
    check('nobody else can', $number('699999999', person('Thief'))[0] === 403 && $back->fresh()->phone === '+237677112233');
    check('nonsense is refused', $number('12345', $rider)[0] !== 200 && $back->fresh()->phone === '+237677112233');
    [$code, $html] = $panel('GET', '/admin/booking-deposit/money-back', [], $staff);
    check('staff see who to pay, how much and where', $code === 200 && str_contains($html, '+237677112233') && str_contains($html, '500'), $code);
    check('and it is on the to-do list', $todo('money_back') === 1, $todo('money_back'));
    $told();
    [$code] = $panel('PUT', '/admin/booking-deposit/money-back/' . $back->id, ['reference' => 'MP241224.1'], $staff);
    $pushes = $told();
    $back->refresh();
    check('sent: kept with the reference, the customer told', $code === 302 && $back->status === 'sent' && $back->reference === 'MP241224.1' && $back->sent_by === $staff->id && str_contains(implode($pushes), 'MP241224.1'), [$code, $back->toArray(), $pushes]);
    $panel('PUT', '/admin/booking-deposit/money-back/' . $back->id, ['reference' => 'OTHER'], $staff);
    check('not twice', $back->fresh()->reference === 'MP241224.1');
    check('the number cannot change any more', $number('655000000', $rider)[0] === 403 && $back->fresh()->phone === '+237677112233');
    [, $b] = api('GET', '/api/customer/ride/deposit/' . $last->id, [], $rider);
    check('the app shows it was sent', $b['data']['deposit']['back_status'] === 'sent' && $b['data']['deposit']['back_reference'] === 'MP241224.1', $b['data']['deposit']);

    /* ---------------------------------------------------------------- the customer cancels */
    DB::table('driver_details')->whereIn('user_id', [$first->id, $second->id])->update(['availability_status' => 'available', 'ride_count' => 0]);
    $earned = fn() => (float)UserAccount::where('user_id', $first->id)->value('receivable_balance');
    $kept = fn(TripRequest $t) => (float)DB::table('transactions')->where('attribute', 'deposit_commission')->where('attribute_id', $t->id)->sum('credit');
    $lost = function () use ($book, $take, $pay, $first, $rider, $of) {
        DB::table('driver_details')->where('user_id', $first->id)->update(['availability_status' => 'available', 'ride_count' => 0]);
        $t = $book();
        $take($t, $first);
        $pay($t);
        api('PUT', '/api/customer/ride/update-status/' . $t->id, ['status' => 'cancelled'], $rider);
        return [$t, DepositCase::where('deposit_id', $of($t)->id)->first()];
    };
    $before = $earned();
    $told();
    [$trip, $case] = $lost();
    $pushes = $told();
    check('the customer cancels: held, nobody is paid', $of($trip)->status === TripDeposit::HELD && $case->situation === 'customer_cancelled' && $case->driver_id === $first->id && $earned() === $before && MoneyBack::count() === 1 && $kept($trip) == 0, [$of($trip)->toArray(), $case?->toArray()]);
    check('told that E-Ride holds it, and that they can complain', (bool)array_filter($pushes, fn($p) => str_contains($p, 'E-Ride holds your')), $pushes);
    check('the distance of the driver is kept', array_key_exists('km_closed', $case->facts), $case->facts);
    check('offered to staff: shared with the driver, 10% for E-Ride', app(DepositCases::class)->suggest($case) === [0.0, 450.0], app(DepositCases::class)->suggest($case));
    [$code] = $askFor($trip, ['reason' => 'asked_me_to_cancel'], $rider);
    $told();
    $decide($case, ['to_customer' => 0, 'to_driver' => 450, 'note' => 'The driver was at the pickup.']);
    $d = $of($trip);
    check('the driver did their part: shared', $code === 200 && $d->status === TripDeposit::FORFEITED && abs($d->driver_share - 450) < 0.01 && abs($d->admin_share - 50) < 0.01 && abs($earned() - $before - 450) < 0.01 && abs($kept($trip) - 50) < 0.01, $d->toArray());
    check('the customer who asked is told why', str_contains(implode($told()), 'The driver was at the pickup.'));
    check('the ledger holds: what E-Ride owes and keeps is the deposit', abs((float)DB::table('transactions')->where('attribute_id', $trip->id)->where('attribute', 'deposit_compensation')->where('user_id', $first->id)->sum('credit') + $kept($trip) - 500) < 0.01);
    [$trip, $case] = $lost();
    $told();
    $decide($case, ['to_customer' => 0]);
    check('kept by E-Ride, nobody asked: no message', $of($trip)->status === TripDeposit::FORFEITED && $of($trip)->driver_share == 0 && abs($kept($trip) - 500) < 0.01 && $told() === []);
    check('asked after the decision: sent to support', $askFor($trip, ['reason' => 'driver_late'], $rider)[0] === 403);
    [$trip, $case] = $lost();
    DB::table('deposit_cases')->where('id', $case->id)->update(['created_at' => now()->subDays(8)]);
    check('a week later it is too late to ask', $askFor($trip, ['reason' => 'driver_late'], $rider)[0] === 403 && $case->fresh()->asked_at === null);
    check('but staff still have to close it', DepositCases::toDecide()->whereKey($case->id)->exists());
    [$code, $html] = $panel('GET', '/admin/booking-deposit/cases?tab=quiet', [], $staff);
    check('it is in "Nobody asked"', $code === 200 && str_contains($html, 'the time to ask is over'), $code);
    [$code, $html] = $panel('GET', '/admin/booking-deposit/cases?tab=decided', [], $staff);
    check('and the decided ones are kept', $code === 200 && str_contains($html, 'The driver was at the pickup.'), $code);
    foreach (['/admin/booking-deposit', '/admin/booking-deposit?status=held', '/admin/booking-deposit/settings', '/admin/driver-report'] as $page) {
        [$code] = $panel('GET', $page, [], $staff);
        check('page ' . $page . ' opens', $code === 200, $code);
    }
    $n = MoneyBack::count();

    /* ---------------------------------------------------------------- the driver left, then the customer stopped looking */
    DB::table('driver_details')->whereIn('user_id', [$first->id, $second->id])->update(['availability_status' => 'available', 'ride_count' => 0]);
    $trip = $book();
    $take($trip, $first);
    $pay($trip);
    $driverCancels($trip, $first);
    $next = TripRequest::where('customer_id', $rider->id)->where('current_status', PENDING)->latest()->first();
    api('PUT', '/api/customer/ride/update-status/' . $next->id, ['status' => 'cancelled'], $rider);
    $case = DepositCase::where('deposit_id', $of($next)->id)->first();
    [, $b] = api('GET', '/api/customer/ride/deposit/' . $next->id, [], $rider);
    $c = $b['data']['deposit']['case'] ?? [];
    check('stopped after the driver left: not a change of mind, and offered back', $case?->hint === 'no_driver_yet' && ($c['situation'] ?? '') === 'search_stopped' && ($c['reasons'][0]['key'] ?? '') === 'no_ride' && app(DepositCases::class)->suggest($case) === [500.0, 0.0] && ($case->facts['before']['driver_id'] ?? null) === $first->id, [$c, $case?->toArray()]);

    /* ---------------------------------------------------------------- paid too late, and where the wallet is on */
    DB::table('driver_details')->whereIn('user_id', [$first->id, $second->id])->update(['availability_status' => 'available', 'ride_count' => 0]);
    $trip = $book();
    $take($trip, $first);
    $d = $of($trip);
    $deposits->expire($d);
    $late = PaymentRequest::create(['payer_id' => $rider->id, 'receiver_id' => $rider->id, 'payment_amount' => 500, 'hook' => TripDepositService::HOOK, 'currency_code' => 'XAF', 'payment_method' => 'fapshi', 'is_paid' => 1, 'attribute' => 'trip_deposit', 'attribute_id' => $d->id,
        'payer_information' => '{}', 'receiver_information' => '{}', 'additional_data' => '{}', 'external_redirect_link' => 'x', 'payment_platform' => 'app']);
    $deposits->onGatewayPaid($late->fresh());
    $deposits->onGatewayPaid($late->fresh());
    $case = DepositCase::where('payment_request_id', $late->id)->get();
    check('paid after the time ran out: held, once', $case->count() === 1 && $case[0]->situation === 'late_payment' && MoneyBack::count() === $n && $wallet($rider) == 0, $case->toArray());
    [$code, $b] = $askFor($trip, ['reason' => 'no_ride'], $rider);
    $decide($case[0], ['to_customer' => 500]);
    check('asked and agreed: to be sent', $code === 200 && MoneyBack::where('payment_request_id', $late->id)->count() === 1 && $of($trip)->status === TripDeposit::EXPIRED, $b);
    $set('payment_wallet_status', 1);
    $trip = $book();
    $take($trip, $first);
    $pay($trip);
    $n = MoneyBack::count();
    $deposits->onTripCancelled($trip->id, 'admin', ACCEPTED);
    $case = DepositCase::where('deposit_id', $of($trip)->id)->first();
    check('E-Ride cancelled: held too, to be given back', $case->situation === 'eride_cancelled' && app(DepositCases::class)->suggest($case) === [500.0, 0.0]);
    $decide($case, ['to_customer' => 500]);
    check('where the admin offers the wallet, it goes there', $wallet($rider) == 500 && MoneyBack::count() === $n && $of($trip)->refunded_to === 'wallet');
    $trip->fresh()->update(['current_status' => CANCELLED]);
    $set('payment_wallet_status', 0);

    /* ---------------------------------------------------------------- parcels */
    DB::table('driver_details')->whereIn('user_id', [$first->id, $second->id])->update(['availability_status' => 'available', 'ride_count' => 0, 'parcel_count' => 0]);
    $weight = DB::table('parcel_weights')->where('is_active', 1)->first();
    $category = DB::table('parcel_categories')->where('is_active', 1)->whereNull('deleted_at')->first();
    $trip = app(\Modules\TripManagement\Service\TripRequestService::class)->createRideRequest(['customer_id' => $rider->id, 'zone_id' => $zone->id, 'actual_fare' => 900, 'estimated_fare' => 900, 'surge_multiplier' => 0, 'estimated_distance' => '2', 'estimated_time' => '6',
        'payment_method' => 'fapshi', 'type' => PARCEL, 'ride_request_type' => null, 'pickup_coordinates' => new Point($from[0], $from[1]), 'destination_coordinates' => new Point($to[0], $to[1]), 'customer_request_coordinates' => new Point($from[0], $from[1]),
        'pickup_address' => 'A', 'destination_address' => 'B', 'intermediate_coordinates' => null, 'payer' => 'sender', 'weight' => 1, 'parcel_category_id' => $category?->id ?? (string)Str::uuid(),
        'sender_name' => 'S', 'sender_phone' => '+237670000001', 'sender_address' => 'A', 'receiver_name' => 'R', 'receiver_phone' => '+237670000002', 'receiver_address' => 'B']);
    $trip = TripRequest::find($trip->id);
    $trip->update(['driver_id' => $first->id, 'current_status' => ACCEPTED, 'otp' => '1234', 'vehicle_category_id' => $fare->vehicle_category_id]);
    $trip->tripStatus()->update([ACCEPTED => now()]);
    $deposits->open($trip->fresh());
    $pay($trip);
    [$code, $b] = $driverCancels($trip, $first);
    $next = TripRequest::where('customer_id', $rider->id)->where('type', PARCEL)->where('current_status', PENDING)->first();
    check('a parcel: the next rider, with the deposit and what is sent', $code === 200 && $next && $of($next)?->status === TripDeposit::PAID && $next->parcel->weight == 1 && $next->parcelUserInfo->firstWhere('user_type', 'receiver')?->contact_number === '+237670000002', [$b, $next?->toArray()]);
});
