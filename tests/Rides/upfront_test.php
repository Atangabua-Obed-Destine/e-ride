<?php
/*
 * Rides paid upfront, at a fixed price, and booked for someone else (ZonePayRules, TripDepositService).
 * Everything runs in one transaction that is rolled back: nothing is left behind, so it runs on any
 * database. Google routes are faked; no push, SMS or payment leaves the machine.
 * Run from anywhere: php tests/Rides/upfront_test.php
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

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Modules\FareManagement\Entities\TripFare;
use Modules\FareManagement\Entities\ZoneWiseDefaultTripFare;
use Modules\TransactionManagement\Entities\Transaction;
use Modules\TripManagement\Entities\TripDeposit;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Lib\ZonePayRules;
use Modules\TripManagement\Service\TripDepositService;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Entities\UserAccount;
use Modules\VehicleManagement\Entities\VehicleCategory;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail) . ']' : '') . "\n";
}

// Every route Google is asked for is 8 km, 15 minutes.
Http::fake(fn() => Http::response(['routes' => [[
    'distanceMeters' => 8000, 'duration' => '900s', 'staticDuration' => '900s',
    'polyline' => ['encodedPolyline' => encodePolyline([[5.96, 10.15], [6.0, 10.15]])],
]]]));

function testUser(string $name, string $type): User
{
    $email = Str::slug($name) . '.' . Str::lower(Str::random(8)) . '@test.invalid';
    User::forceCreate([
        'first_name' => $name, 'last_name' => 'Test', 'email' => $email, 'phone' => '+2376' . random_int(10000000, 99999999),
        'password' => bcrypt(Str::random(16)), 'user_type' => $type, 'is_active' => 1,
    ]);
    $user = User::where('email', $email)->firstOrFail();
    UserAccount::firstOrCreate(['user_id' => $user->id]);
    // Real users always have a level (the ledger checks it when a trip is paid).
    $level = \Modules\UserManagement\Entities\UserLevel::where('user_type', $type)->orderBy('sequence')->first();
    if ($level) {
        $user->forceFill(['user_level_id' => $level->id])->save();
    }
    return $user;
}

DB::beginTransaction();
try {
    $fare = TripFare::query()->whereHas('vehicleCategory', fn($q) => $q->where('type', '!=', 'motor_bike'))->firstOrFail();
    $zoneId = $fare->zone_id;
    $categoryId = $fare->vehicle_category_id;
    $zoneFare = ZoneWiseDefaultTripFare::where('zone_id', $zoneId)->firstOrFail();
    $vat = (float)(get_cache('vat_percent') ?? 0);
    $customer = testUser('Upfront Booker', 'customer');
    $driver = testUser('Upfront Driver', 'driver');
    $deposits = app(TripDepositService::class);

    $setZone = function (array $rules) use ($zoneFare) {
        $zoneFare->forceFill($rules + ['pay_timing' => 'after', 'fare_mode' => 'final', 'upfront_booking_fee' => 0,
                'someone_else_status' => 0, 'someone_else_booking_fee' => 0])->save();
        ZonePayRules::forget();
    };

    // A new ride as the controller makes it: the estimate (VAT included) and what the zone says.
    $book = function (float $estimate, bool $forSomeone = false, array $extra = []) use ($zoneId, $categoryId, $customer) {
        $pay = ZonePayRules::forBooking($zoneId, $forSomeone);
        $trip = app(\Modules\TripManagement\Service\TripRequestService::class)->createRideRequest([
            'customer_id' => $customer->id, 'vehicle_category_id' => $categoryId, 'zone_id' => $zoneId,
            'actual_fare' => $estimate, 'estimated_fare' => $estimate, 'surge_multiplier' => 0, 'estimated_distance' => '5',
            'estimated_time' => '10', 'payment_method' => 'fapshi', 'type' => RIDE_REQUEST, 'ride_request_type' => 'regular',
            'pickup_coordinates' => new Point(5.96, 10.15), 'destination_coordinates' => new Point(6.0, 10.15),
            'customer_request_coordinates' => new Point(5.96, 10.15), 'pickup_address' => 'Test pickup', 'destination_address' => 'Test drop',
            'intermediate_coordinates' => null, 'passenger_count' => 2,
            'for_someone' => $forSomeone, 'rider_name' => $forSomeone ? 'Mama Test' : null, 'rider_phone' => $forSomeone ? '+237670000000' : null,
        ] + $pay + $extra);
        return TripRequest::with(['fee', 'time', 'coordinate', 'tripStatus'])->find($trip->id);
    };
    $accept = function (TripRequest $trip) use ($driver, $deposits) {
        $trip->update(['driver_id' => $driver->id, 'current_status' => ACCEPTED, 'otp' => '0000']);
        $trip->tripStatus()->update([ACCEPTED => now()]);
        return $deposits->open($trip->fresh());
    };
    $payMomo = function (TripDeposit $deposit, int $minutesAgo = 10) {
        $deposit->forceFill(['status' => TripDeposit::PAID, 'payment_method' => 'fapshi', 'paid_at' => now()->subMinutes($minutesAgo)])->save();
        return $deposit->fresh();
    };
    $complete = function (TripRequest $trip) use ($customer) {
        $trip->update(['current_status' => COMPLETED]);
        $coordinate = $trip->coordinate()->first();
        $coordinate->drop_coordinates = new Point(6.0, 10.15);
        $coordinate->save();
        $trip->tripStatus()->update([ONGOING => now()->subMinutes(20), COMPLETED => now()]);
        auth('api')->setUser($customer);
        app(\Modules\TripManagement\Http\Controllers\Api\Customer\TripRequestController::class)
            ->finalFareCalculation(new Request(['trip_request_id' => $trip->id]));
        return TripRequest::with('fee')->find($trip->id);
    };
    $feeBooked = fn(TripRequest $trip) => (float)Transaction::where('attribute', 'booking_fee')->where('attribute_id', $trip->id)->sum('credit');
    $wallet = fn() => (float)UserAccount::where('user_id', $customer->id)->value('wallet_balance');

    // ---------------------------------------------------------------- rules
    $setZone(['pay_timing' => 'upfront', 'fare_mode' => 'final', 'upfront_booking_fee' => 300, 'someone_else_status' => 1, 'someone_else_booking_fee' => 500]);
    $own = ZonePayRules::forBooking($zoneId, false);
    check('upfront zone: own ride is upfront, at the estimate, with the upfront fee', $own === ['pay_upfront' => true, 'fixed_fare' => true, 'booking_fee' => 300.0], $own);
    $other = ZonePayRules::forBooking($zoneId, true);
    check('someone else: upfront, at the estimate, with the someone-else fee only', $other === ['pay_upfront' => true, 'fixed_fare' => true, 'booking_fee' => 500.0], $other);
    $setZone(['pay_timing' => 'after', 'fare_mode' => 'estimate']);
    check('pay after, estimate: fixed, not upfront, no fee', ZonePayRules::forBooking($zoneId, false) === ['pay_upfront' => false, 'fixed_fare' => true, 'booking_fee' => 0.0]);
    $setZone([]);
    check('pay after, worked out at the end: as before', ZonePayRules::forBooking($zoneId, false) === ['pay_upfront' => false, 'fixed_fare' => false, 'booking_fee' => 0.0]);
    check('someone else is still always upfront when the zone pays after', ZonePayRules::forBooking($zoneId, true)['pay_upfront'] === true);
    $bike = new VehicleCategory(['type' => 'motor_bike']);
    check('a motorbike takes 1 person', ZonePayRules::maxPassengers($bike) === 1);
    check('a car with no seats set takes 4', ZonePayRules::maxPassengers(new VehicleCategory(['type' => 'car'])) === 4);
    check('a category with 7 seats takes 7', ZonePayRules::maxPassengers(new VehicleCategory(['type' => 'car', 'seats' => 7])) === 7);

    // The controller's booking check (private): passenger cap, someone-else needs the zone and a phone.
    $controller = app(\Modules\TripManagement\Http\Controllers\Api\Customer\TripRequestController::class);
    $applyRules = new ReflectionMethod($controller, 'applyPayRules');
    $req = fn(array $in) => new Request($in + ['type' => RIDE_REQUEST, 'vehicle_category_id' => $categoryId, 'payment_method' => 'cash']);
    $max = ZonePayRules::maxPassengers($categoryId);
    check('too many people is refused', ($applyRules->invoke($controller, $req(['passenger_count' => $max + 1]), $zoneId, false, false)[0] ?? null) === 'passenger_count');
    check('someone else is refused when the zone has it off', ($applyRules->invoke($controller, $req(['for_someone' => '1', 'rider_phone' => '670000000']), $zoneId, false, false)[0] ?? null) === 'for_someone');
    $setZone(['someone_else_status' => 1, 'someone_else_booking_fee' => 500]);
    check('someone else needs the rider phone', ($applyRules->invoke($controller, $req(['for_someone' => '1', 'rider_phone' => '12']), $zoneId, false, false)[0] ?? null) === 'rider_phone');
    $r = $req(['for_someone' => '1', 'rider_phone' => '+237 670 00 00 00', 'rider_name' => ' Mama <b>Test</b> ', 'passenger_count' => 2]);
    check('someone else accepted', $applyRules->invoke($controller, $r, $zoneId, false, false) === null);
    check('someone else: rider phone cleaned, name kept as text', $r->rider_phone === '+237670000000' && $r->rider_name === 'Mama Test', [$r->rider_phone, $r->rider_name]);
    check('someone else: upfront + fee put on the booking, cash dropped', $r->pay_upfront === true && $r->booking_fee == 500 && $r->payment_method === null);
    check('someone else refused on an emergency ride', ($applyRules->invoke($controller, $req(['for_someone' => '1', 'rider_phone' => '670000000']), $zoneId, false, true)[0] ?? null) === 'for_someone');

    // ------------------------------------------------- own ride, paid upfront by MoMo, completed
    $setZone(['pay_timing' => 'upfront', 'upfront_booking_fee' => 300]);
    $trip = $book(2200);
    check('upfront ride stored: upfront, fixed, fee 300, 2 people', $trip->pay_upfront && $trip->fixed_fare && $trip->booking_fee == 300 && $trip->passenger_count === 2);
    $deposit = $accept($trip);
    check('accept opens a full payment: fare + fee', $deposit && $deposit->kind === 'full' && $deposit->amount == 2500 && $deposit->booking_fee == 300, $deposit?->only(['kind', 'amount', 'booking_fee']));
    check('the driver may not set off before it is paid', $deposits->blocksStart($trip->fresh()));
    [$title] = $deposits->acceptPush($trip->fresh(['driver']), $deposit);
    check('the accept push asks to pay the ride', str_contains((string)$title, 'pay your ride'), $title);
    $deposit = $payMomo($deposit);
    $walletBefore = $wallet();
    $trip = $complete($trip->fresh());
    check('completed: the fare is the price shown (no route recount)', abs($trip->paid_fare - 2200) < 0.01, $trip->paid_fare);
    check('completed: settled at once, nothing more to pay', $trip->payment_status === PAID && $trip->payment_method === 'fapshi', [$trip->payment_status, $trip->payment_method]);
    $deposit = $deposit->fresh();
    check('payment counted toward the fare, fee kept apart', $deposit->status === TripDeposit::APPLIED && $deposit->applied_amount == 2200 && $deposit->admin_share == 300, $deposit->only(['status', 'applied_amount', 'admin_share']));
    check('E-Ride booked its 300 fee once', abs($feeBooked($trip) - 300) < 0.01, $feeBooked($trip));
    check('no surplus went to the wallet', abs($wallet() - $walletBefore) < 0.01);
    check('settling again does nothing', $deposits->settleCovered($trip->fresh()) === false && abs($feeBooked($trip) - 300) < 0.01);
    $driverEarning = $trip->paid_fare - $trip->fee->admin_commission;
    check('the driver earns from the fare, not the fee', $driverEarning > 0 && $driverEarning <= 2200, $driverEarning);

    // ----------------------------------------- own ride, upfront, with a discount given at booking
    $trip = $book(2200, false, []);
    $trip->update(['discount_amount' => 100]); // before VAT
    $deposit = $accept($trip->fresh());
    $expected = round((2200 / (1 + $vat / 100) - 100) * (1 + $vat / 100), 2);
    check('a booking discount lowers the upfront price', abs($deposit->amount - ($expected + 300)) < 0.02, [$deposit->amount, $expected + 300]);

    // ------------------------------- booking deposit (not upfront) that covers the whole fare
    $setZone(['fare_mode' => 'estimate']);
    $plainDeposit = function (TripRequest $trip, float $amount) use ($driver, $customer, $zoneId, $categoryId) {
        $trip->update(['driver_id' => $driver->id, 'current_status' => ACCEPTED, 'otp' => '0000']);
        $trip->tripStatus()->update([ACCEPTED => now()]);
        return TripDeposit::forceCreate([
            'trip_request_id' => $trip->id, 'customer_id' => $customer->id, 'driver_id' => $driver->id, 'zone_id' => $zoneId,
            'vehicle_category_id' => $categoryId, 'amount' => $amount, 'kind' => 'deposit', 'booking_fee' => 0,
            'status' => TripDeposit::PAID, 'payment_method' => 'fapshi', 'due_at' => now(), 'paid_at' => now()->subMinutes(10),
        ]);
    };
    $trip = $book(400);
    check('pay-after ride with a deposit: not upfront', !$trip->pay_upfront && $trip->fixed_fare);
    $deposit = $plainDeposit($trip, 500);
    $walletBefore = $wallet();
    $trip = $complete($trip->fresh());
    check('deposit covers the fare: settled at once, by Mobile Money', $trip->payment_status === PAID && $trip->payment_method === 'fapshi', [$trip->payment_status, $trip->payment_method, $trip->paid_fare]);
    $deposit = $deposit->fresh();
    check('the deposit is the least a ride costs: 400 becomes 500, nothing left over', $deposit->status === TripDeposit::APPLIED && abs($deposit->applied_amount - 500) < 0.01 && $deposit->refunded_amount == 0 && abs($deposit->minimum_added - 100) < 0.01 && abs($trip->paid_fare - 500) < 0.01, $deposit->only(['status', 'applied_amount', 'refunded_amount', 'minimum_added']));
    check('deposit: nothing goes to a wallet', abs($wallet() - $walletBefore) < 0.01, $wallet() - $walletBefore);
    check('deposit: no booking fee booked', $feeBooked($trip) == 0);

    $trip = $book(2200);
    $deposit = $plainDeposit($trip, 500);
    $trip = $complete($trip->fresh());
    check('deposit smaller than the fare: not settled, the customer pays the rest', $trip->payment_status !== PAID && $deposit->fresh()->status === TripDeposit::PAID, [$trip->payment_status, $deposit->fresh()->status]);
    $setZone(['pay_timing' => 'upfront', 'upfront_booking_fee' => 300]);

    // ----------------------------------------------------------- cancelled: held, staff decide
    $cases = app(\Modules\TripManagement\Service\DepositCases::class);
    $boss = \Modules\UserManagement\Entities\User::where('user_type', 'super-admin')->first();
    $caseOf = fn($deposit) => \Modules\TripManagement\Entities\DepositCase::where('deposit_id', $deposit->id)->first();
    $trip = $book(2000);
    $deposit = $payMomo($accept($trip), 10);
    $walletBefore = $wallet();
    $deposits->onTripCancelled($trip->id, 'customer', ACCEPTED);
    $case = $caseOf($deposit);
    check('late cancel: held, nothing moves by itself', $deposit->fresh()->status === TripDeposit::HELD && abs($wallet() - $walletBefore) < 0.01 && $feeBooked($trip) == 0);
    check('late cancel: suggested, only the fee is kept', $cases->suggest($case) === [2000.0, 0.0], $cases->suggest($case));
    $cases->decide($case, $boss, 2000, 0, null);
    $deposit = $deposit->fresh();
    check('decided: only the fee is kept', $deposit->status === TripDeposit::FORFEITED && $deposit->admin_share == 300 && $deposit->refunded_amount == 2000 && $deposit->driver_share == 0,
        $deposit->only(['status', 'admin_share', 'refunded_amount', 'driver_share']));
    check('decided: the fare is back in the wallet', abs($wallet() - $walletBefore - 2000) < 0.01);
    check('decided: E-Ride booked the fee', abs($feeBooked($trip) - 300) < 0.01);

    $trip = $book(2000);
    $deposit = $payMomo($accept($trip), 10);
    $walletBefore = $wallet();
    $deposits->onTripCancelled($trip->id, 'driver', ACCEPTED);
    $case = $caseOf($deposit);
    check('driver cancels: held, everything suggested back, fee too', $deposit->fresh()->status === TripDeposit::HELD && $cases->suggest($case) === [2300.0, 0.0], $cases->suggest($case));
    $cases->decide($case, $boss, 2300, 0, null);
    check('decided: everything back', $deposit->fresh()->status === TripDeposit::REFUNDED && abs($wallet() - $walletBefore - 2300) < 0.01 && $feeBooked($trip) == 0);

    // ------------------------------------------------------------------ someone else
    $setZone(['pay_timing' => 'after', 'someone_else_status' => 1, 'someone_else_booking_fee' => 500]);
    $trip = $book(1800, true);
    check('someone else stored: rider, upfront, fixed, fee 500', $trip->for_someone && $trip->rider_name === 'Mama Test' && $trip->pay_upfront && $trip->fixed_fare && $trip->booking_fee == 500);
    $deposit = $accept($trip);
    check('someone else: the booker pays fare + fee', $deposit->amount == 2300 && $deposit->booking_fee == 500);
    [$title, $body] = $deposits->acceptPush($trip->fresh(['driver']), $deposit);
    check('someone else: the push names the rider', str_contains((string)$body, 'Mama Test'), $body);
    $resource = (new \Modules\TripManagement\Transformers\TripRequestResource($trip->fresh(['deposit'])))->toArray(new Request());
    check('the trip shows rider, people and pay fields', $resource['rider_phone'] === '+237670000000' && $resource['passenger_count'] === 2 && $resource['pay_upfront'] === true && $resource['booking_fee'] == 500.0);
    check('the deposit shows its kind and fee', ($resource['deposit']['kind'] ?? null) === 'full' && ($resource['deposit']['booking_fee'] ?? null) == 500.0);
    $payMomo($deposit);
    $trip = $complete($trip->fresh());
    check('someone else completed: settled at the price, fee booked', $trip->payment_status === PAID && abs($trip->paid_fare - 1800) < 0.01 && abs($feeBooked($trip) - 500) < 0.01, [$trip->payment_status, $trip->paid_fare]);

    // ------------------------------------------------------ pay after: estimate vs worked out again
    $setZone(['pay_timing' => 'after', 'fare_mode' => 'estimate']);
    $trip = $book(1500);
    check('pay after at the estimate: no payment asked at accept beyond the usual deposit', ($accept($trip)?->kind ?? 'deposit') === 'deposit');
    $trip = $complete($trip->fresh());
    check('pay after at the estimate: the fare is the price shown', abs($trip->paid_fare - 1500) < 0.01 && $trip->payment_status !== PAID, [$trip->paid_fare, $trip->payment_status]);

    $setZone([]);
    $trip = $book(1500);
    $accept($trip);
    $trip = $complete($trip->fresh());
    check('pay after worked out again: the 8 km route sets the fare, not the estimate', abs($trip->paid_fare - 1500) > 1, $trip->paid_fare);

    // ------------------------------------------------------------ the driver's car photos (driver app)
    $vehicle = \Modules\VehicleManagement\Entities\Vehicle::forceCreate([
        'brand_id' => \Modules\VehicleManagement\Entities\VehicleBrand::value('id'), 'model_id' => \Modules\VehicleManagement\Entities\VehicleModel::value('id'),
        'category_id' => $categoryId, 'licence_plate_number' => 'TEST 1', 'licence_expire_date' => now()->addYear()->toDateString(),
        'fuel_type' => 'petrol', 'ownership' => 'driver', 'driver_id' => $driver->id, 'is_active' => 1, 'vehicle_request_status' => 'approved',
    ]);
    auth('api')->setUser($driver);
    $looks = app(\Modules\VehicleManagement\Http\Controllers\Api\Driver\VehicleLooksController::class);
    $req = new Request(['color' => ' White ']);
    $req->files->set('photos', [\Illuminate\Http\UploadedFile::fake()->image('front.jpg', 400, 300)]);
    $res = json_decode($looks->update($req)->getContent(), true);
    $saved = $vehicle->fresh();
    check('driver saves colour and a photo', $saved->color === 'White' && count((array)$saved->photos) === 1 && count($res['data']['photos'] ?? []) === 1, $res);
    $name = $saved->photos[0] ?? '';
    $res = json_decode($looks->update(new Request(['color' => 'White', 'remove' => [$name]]))->getContent(), true);
    check('driver removes the photo', empty($vehicle->fresh()->photos) && ($res['data']['photos'] ?? null) === []);
    \Illuminate\Support\Facades\Storage::disk('public')->delete(\Modules\VehicleManagement\Http\Controllers\Web\Admin\VehicleLooksController::DIR . $name);
} catch (Throwable $e) {
    $fail++;
    echo 'FAIL exception: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . "\n";
} finally {
    DB::rollBack();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
