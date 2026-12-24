<?php

namespace Modules\TripManagement\Service;

use App\Events\CustomerDepositPaidEvent;
use App\Events\CustomerTripCancelledEvent;
use App\Events\TripDepositExpiredEvent;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Modules\FareManagement\Entities\TripFare;
use Modules\FareManagement\Entities\ZoneWiseDefaultTripFare;
use Modules\Gateways\Entities\FapshiTransaction;
use Modules\Gateways\Entities\PaymentRequest;
use Modules\Gateways\Library\Payer;
use Modules\Gateways\Library\Payment as PaymentInfo;
use Modules\Gateways\Library\Receiver;
use Modules\Gateways\Services\FapshiPayments;
use Modules\Gateways\Traits\Payment;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\TransactionManagement\Entities\Transaction;
use Modules\TripManagement\Entities\DepositCase;
use Modules\TripManagement\Entities\MoneyBack;
use Modules\TripManagement\Entities\TripDeposit;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Lib\DepositSettings;
use Modules\TripManagement\Lib\PaymentWays;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Entities\UserAccount;
use Modules\UserManagement\Entities\UserLastLocation;
use Modules\UserManagement\Service\Interfaces\DriverDetailServiceInterface;
use Throwable;

/**
 * Booking deposit. After a driver accepts a ride or parcel, the customer pays
 * a small deposit (wallet or MoMo) before the driver sets off. A scheduled ride
 * pays it when it is booked, before any driver sees it, or (admin's choice)
 * once a driver has accepted, a set time before the pickup. Every change
 * goes through here under a row lock, so the webhook, the scheduler and taps
 * in both apps can race safely.
 *
 * The deposit is always the deposit (E-Ride, 2026-12-24): it counts toward the fare and is the
 * least a ride costs, so nothing of it is left over (raiseToDeposit). When the driver cancels it
 * stays on the booking and goes to the next driver (carryOver). When there is no ride in the end,
 * E-Ride holds it (hold) and staff decide: nothing goes back, nor to the driver, by itself.
 * An upfront payment (kind full) is the fare itself, and follows the same rule.
 *
 * Money:
 *  - Paying moves nothing into the admin ledger: E-Ride just holds it.
 *  - Trip paid (completed, or cancelled during the trip): the deposit counts
 *    toward the fare ("applied"). Wallet: it goes back into the wallet just
 *    before the normal wallet payment takes the whole fare. MoMo: the gateway
 *    charges the fare minus the deposit, and the normal digital ledger books
 *    the whole fare. Cash: the driver collects the fare minus the deposit, and
 *    the deposit is moved to what E-Ride owes the driver.
 *  - No ride, whoever cancelled: held, with a case (DepositCases). The customer asks for it in the
 *    app; staff decide how much goes back to the customer (giveBack: the wallet where the admin
 *    offers it, else Mobile Money, sent by staff), to the driver (receivable) and to E-Ride.
 *  - A MoMo payment that lands after the deposit closed, or twice, is a case of its own.
 */
class TripDepositService
{
    use Payment;

    public const HOOK = 'tripDepositPaymentUpdate';
    public const ATTRIBUTE = 'trip_deposit';
    /** A MoMo payment in progress when time runs out gets this much longer. */
    public const MOMO_GRACE_SECONDS = 120;
    /** A driver this close to the pickup has arrived. */
    public const ARRIVED_METERS = 200;
    /** "We couldn't agree" needs the driver at the pickup (a little looser: trucks park further away). */
    public const NO_AGREEMENT_METERS = 300;

    // ---------------------------------------------------------------- amounts

    /** The deposit for a trip, from its zone and vehicle category. 0 means none. */
    public function amountFor(TripRequest $trip): float
    {
        // Paid upfront (ZonePayRules): the whole price shown when booking, plus E-Ride's booking fee.
        if ($trip->pay_upfront && !$trip->is_move) {
            return round($this->upfrontPrice($trip) + max(0, (float)$trip->booking_fee), 2);
        }
        if (!DepositSettings::forTrip($trip)['status'] || $this->isStoreOrderTrip($trip) || !$trip->zone_id) {
            return 0;
        }
        // Health rides: no deposit step when the admin turned it off for them (Trip management > Health rides).
        if ($trip->is_health_ride && !\Modules\TripManagement\Lib\HealthRideSettings::all()['deposit']) {
            return 0;
        }
        return $this->amountForCategory($trip->zone_id, $trip->vehicle_category_id);
    }

    public function amountForCategory(?string $zoneId, ?string $vehicleCategoryId): float
    {
        if (!$zoneId) {
            return 0;
        }
        $amount = $vehicleCategoryId
            ? TripFare::where('zone_id', $zoneId)->where('vehicle_category_id', $vehicleCategoryId)->value('booking_deposit')
            : null;
        if ($amount === null) {
            $amount = ZoneWiseDefaultTripFare::where('zone_id', $zoneId)->value('booking_deposit');
        }
        return round(max(0, (float)$amount), 2);
    }

    /**
     * The price of a ride paid upfront, VAT included, as the customer saw it when booking:
     * the booked fare (or the accepted bid) less the automatic discount given at booking.
     */
    public function upfrontPrice(TripRequest $trip): float
    {
        $vat = (float)(get_cache('vat_percent') ?? 0);
        $price = (float)$trip->actual_fare;
        $discount = (float)($trip->discount_amount ?? 0);
        if ($discount > 0) {
            $price = (($price / (1 + $vat / 100)) - $discount) * (1 + $vat / 100);
        }
        return round(max(0, $price), 2);
    }

    /** What a new deposit for this trip is: the small deposit, or the whole price paid upfront. */
    protected function kindFor(TripRequest $trip): array
    {
        $full = $trip->pay_upfront && !$trip->is_move;
        return [
            'kind' => $full ? TripDeposit::KIND_FULL : TripDeposit::KIND_DEPOSIT,
            'booking_fee' => $full ? round(max(0, (float)$trip->booking_fee), 2) : 0,
        ];
    }

    /** The part of a deposit that is E-Ride's booking fee (only on an upfront payment). */
    public function feePart(TripDeposit $deposit): float
    {
        return $deposit->isFull() ? round(min((float)$deposit->amount, max(0, (float)$deposit->booking_fee)), 2) : 0.0;
    }

    public function forTrip(string $tripId): ?TripDeposit
    {
        return TripDeposit::where('trip_request_id', $tripId)->first();
    }

    /** The driver may not start (or set off on) the trip yet. */
    public function blocksStart(TripRequest $trip): bool
    {
        return TripDeposit::where('trip_request_id', $trip->id)->where('status', TripDeposit::AWAITING)->exists();
    }

    /**
     * What the customer still owes when the trip is paid.
     *
     * @return array{deposit: float, applied: float, due: float}
     */
    public function amountDue(TripRequest $trip, float $total): array
    {
        $deposit = TripDeposit::where('trip_request_id', $trip->id)->where('status', TripDeposit::PAID)->first();
        $applied = $deposit ? min($deposit->amount, max(0, $total)) : 0;
        return [
            'deposit' => $deposit ? round($deposit->amount, 2) : 0,
            'applied' => round($applied, 2),
            'due' => round(max(0, $total - $applied), 2),
        ];
    }

    // ------------------------------------------------------------------ open

    /** A scheduled ride whose deposit is paid when it is booked (the admin's choice). */
    public function takesAtBooking(TripRequest $trip): bool
    {
        return $trip->ride_request_type == SCHEDULED && !$trip->is_move
            && DepositSettings::forTrip($trip)['scheduled_timing'] === 'booking';
    }

    /** When a scheduled ride's deposit is asked for, in 'before_pickup' timing (otherwise at accept or booking: null). */
    public function scheduledOpensAt(TripRequest $trip): ?Carbon
    {
        if ($trip->ride_request_type != SCHEDULED || !$trip->scheduled_at || $trip->is_move
            || DepositSettings::forTrip($trip)['scheduled_timing'] !== 'before_pickup') {
            return null;
        }
        return Carbon::parse($trip->scheduled_at)->subMinutes(DepositSettings::forTrip($trip)['scheduled_before_minutes']);
    }

    /**
     * A scheduled ride was just booked: in 'booking' timing the customer pays now,
     * and drivers hear of the ride only once it is paid.
     */
    public function openAtBooking(TripRequest $trip): ?TripDeposit
    {
        if (!$this->takesAtBooking($trip)) {
            return null;
        }
        $amount = $this->amountFor($trip);
        if ($amount <= 0) {
            return null;
        }
        return DB::transaction(function () use ($trip, $amount) {
            return TripDeposit::where('trip_request_id', $trip->id)->lockForUpdate()->first() ?? TripDeposit::create([
                'trip_request_id' => $trip->id,
                'customer_id' => $trip->customer_id,
                'driver_id' => null,
                'zone_id' => $trip->zone_id,
                'vehicle_category_id' => $trip->vehicle_category_id,
                'amount' => $amount,
                ...$this->kindFor($trip),
                'status' => TripDeposit::AWAITING,
                // The customer is in the app, booking: the same time as for a ride now.
                'due_at' => now()->addMinutes(DepositSettings::forTrip($trip)['window_minutes']),
            ]);
        });
    }

    /** A scheduled ride still waiting for its deposit: drivers do not hear of it yet. */
    public function awaitingAtBooking(TripRequest $trip): bool
    {
        return $trip->ride_request_type == SCHEDULED && !$trip->driver_id
            && TripDeposit::where('trip_request_id', $trip->id)->where('status', TripDeposit::AWAITING)->exists();
    }

    /**
     * Called once a driver has accepted (or the customer accepted a bid). A deposit
     * paid at booking now belongs to that driver too. A scheduled ride in
     * 'before_pickup' timing opens it only when that time comes (scheduled-rides:tick).
     */
    public function open(TripRequest $trip): ?TripDeposit
    {
        $existing = TripDeposit::where('trip_request_id', $trip->id)->first();
        if ($existing) {
            if (!$existing->driver_id && $trip->driver_id) {
                $existing->update(['driver_id' => $trip->driver_id, 'driver_km_paid' => $existing->isPaid() ? app(DepositCases::class)->driverKm($trip) : null]);
            }
            return $existing;
        }
        $amount = $this->amountFor($trip);
        if ($amount <= 0) {
            return null;
        }
        $settings = DepositSettings::forTrip($trip);
        $minutes = $settings['window_minutes'];
        if ($trip->ride_request_type == SCHEDULED) {
            $opensAt = $this->scheduledOpensAt($trip);
            if ($opensAt && $opensAt->isFuture()) {
                return null;
            }
            $minutes = $settings['scheduled_window_minutes'];
            // Never later than the pickup itself (a driver accepting at the last minute).
            if ($trip->scheduled_at) {
                $minutes = max($settings['window_minutes'], min($minutes, (int)floor(now()->diffInMinutes(Carbon::parse($trip->scheduled_at), false))));
            }
        }
        return DB::transaction(function () use ($trip, $amount, $minutes) {
            $existing = TripDeposit::where('trip_request_id', $trip->id)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            return TripDeposit::create([
                'trip_request_id' => $trip->id,
                'customer_id' => $trip->customer_id,
                'driver_id' => $trip->driver_id,
                'zone_id' => $trip->zone_id,
                'vehicle_category_id' => $trip->vehicle_category_id,
                'amount' => $amount,
                ...$this->kindFor($trip),
                'status' => TripDeposit::AWAITING,
                'due_at' => now()->addMinutes($minutes),
            ]);
        });
    }

    /**
     * 'before_pickup' timing: the time came to ask a scheduled ride's deposit (scheduled-rides:tick).
     * Opens it and asks the customer. Null when it is not time, or nothing is asked.
     */
    public function openScheduledDue(TripRequest $trip): ?TripDeposit
    {
        if (!$trip->driver_id || !in_array($trip->current_status, [ACCEPTED, OUT_FOR_PICKUP]) || TripDeposit::where('trip_request_id', $trip->id)->exists()) {
            return null;
        }
        $deposit = $this->open($trip);
        if (!$deposit || $deposit->status !== TripDeposit::AWAITING) {
            return null;
        }
        $minutes = max(1, (int)ceil(now()->diffInSeconds($deposit->due_at, false) / 60));
        $this->push($trip->customer, $trip, 'deposit_due',
            'Confirm your scheduled ride',
            'Pay the {amount} deposit within {minutes} min to keep your driver for the ride at {time}. It counts toward your fare.',
            ['amount' => getCurrencyFormat($deposit->amount), 'minutes' => $minutes, 'time' => Carbon::parse($trip->scheduled_at)->format('H:i')], $this->ring($trip, $deposit));
        return $deposit;
    }

    /** Extra push fields that make the customer's phone ring to pay, until when, and the button. */
    public function ring(TripRequest $trip, TripDeposit $deposit): array
    {
        return [
            'ring' => 'deposit',
            'ring_until' => (string)$deposit->due_at?->toIso8601String(),
            'button' => translate(key: 'Pay now', locale: $trip->customer?->current_language_key),
        ];
    }

    /** The "driver found" push, asking for the deposit. [title, body] in the customer's language. */
    public function acceptPush(TripRequest $trip, TripDeposit $deposit): array
    {
        if ($deposit->status !== TripDeposit::AWAITING) {
            return [null, null]; // paid at booking: the normal "driver accepted" push
        }
        $locale = $trip->customer?->current_language_key;
        $minutes = max(1, (int)ceil(now()->diffInSeconds($deposit->due_at, false) / 60));
        if ($deposit->isFull()) {
            // The whole price, upfront: nothing more to pay at the end.
            $replace = [
                'driver' => trim((string)$trip->driver?->first_name) ?: translate(key: 'A driver', locale: $locale),
                'rider' => trim((string)$trip->rider_name) ?: translate(key: 'your rider', locale: $locale),
                'amount' => getCurrencyFormat($deposit->amount),
                'minutes' => $minutes,
            ];
            return $trip->for_someone ? [
                translate(key: 'Driver found: pay for the ride', locale: $locale),
                translate(key: '{driver} accepted the ride for {rider}. Pay {amount} within {minutes} min so the driver sets off.', replace: $replace, locale: $locale),
            ] : [
                translate(key: 'Driver found: pay your ride', locale: $locale),
                translate(key: 'Pay {amount} within {minutes} min so your driver sets off. Nothing more to pay at the end.', replace: $replace, locale: $locale),
            ];
        }
        if ($trip->ride_request_type == SCHEDULED && $trip->scheduled_at && !$trip->is_move) {
            // A ride booked ahead: it is booked once the deposit is paid.
            $at = Carbon::parse($trip->scheduled_at);
            return [
                translate(key: 'Driver found: confirm your ride', locale: $locale),
                translate(key: '{driver} accepted your ride at {time}. Pay the {amount} deposit within {minutes} min to book it. It counts toward your fare.', replace: [
                    'driver' => trim((string)$trip->driver?->first_name) ?: translate(key: 'A driver', locale: $locale),
                    'time' => $at->isToday() ? $at->format('H:i') : $at->format('D d M, H:i'),
                    'amount' => getCurrencyFormat($deposit->amount),
                    'minutes' => $minutes,
                ], locale: $locale),
            ];
        }
        if ($trip->is_move) {
            return [
                translate(key: 'Truck found: confirm with the booking fee', locale: $locale),
                translate(key: 'Pay {amount} within {minutes} min so your driver sets off. You agree the price of the move with the driver.', replace: [
                    'amount' => getCurrencyFormat($deposit->amount),
                    'minutes' => $minutes,
                ], locale: $locale),
            ];
        }
        return [
            translate(key: 'Driver found: confirm with your deposit', locale: $locale),
            translate(key: 'Pay {amount} within {minutes} min so your driver sets off. It counts toward your fare.', replace: [
                'amount' => getCurrencyFormat($deposit->amount),
                'minutes' => $minutes,
            ], locale: $locale),
        ];
    }

    // ------------------------------------------------------------------- pay

    public function payWithWallet(TripDeposit $deposit, User $customer): TripDeposit
    {
        return DB::transaction(function () use ($deposit, $customer) {
            $deposit = TripDeposit::whereKey($deposit->id)->lockForUpdate()->firstOrFail();
            if ($deposit->customer_id !== $customer->id) {
                throw ValidationException::withMessages(['deposit' => translate('This deposit is not yours.')]);
            }
            if ($deposit->status === TripDeposit::PAID) {
                return $deposit;
            }
            $this->assertPayable($deposit);
            $account = UserAccount::where('user_id', $customer->id)->lockForUpdate()->first();
            if (!$account || $account->wallet_balance + 0.00001 < $deposit->amount) {
                throw ValidationException::withMessages(['deposit' => translate('Your wallet balance is too low for this deposit.')]);
            }
            $account->wallet_balance -= $deposit->amount;
            $account->save();
            Transaction::create([
                'attribute' => 'trip_deposit_payment',
                'attribute_id' => $deposit->trip_request_id,
                'debit' => $deposit->amount,
                'balance' => $account->wallet_balance,
                'user_id' => $customer->id,
                'account' => 'wallet_balance',
                'trx_type' => 'Booking deposit paid from customer wallet',
            ]);
            return $this->markPaid($deposit, 'wallet');
        });
    }

    /** A signed link the app opens in its payment webview (no auth header there). */
    public function payUrl(TripDeposit $deposit, string $gateway): string
    {
        // Signed on the path only, so it survives the HTTPS proxy in front.
        return url(URL::temporarySignedRoute('trip-deposit.pay', now()->addMinutes(30), [
            'deposit' => $deposit->id,
            'payment_method' => $gateway,
        ], absolute: false));
    }

    /** The gateway's checkout link. */
    public function paymentLink(TripDeposit $deposit, string $gateway): string
    {
        $this->assertPayable($deposit);
        $customer = User::findOrFail($deposit->customer_id);
        $paymentInfo = new PaymentInfo(
            hook: self::HOOK,
            currencyCode: businessConfig('currency_code')?->value ?? 'XAF',
            paymentMethod: $gateway,
            paymentPlatform: 'mono',
            payerId: $customer->id,
            receiverId: '100',
            additionalData: [
                'business_name' => businessConfig('business_name')?->value,
                'business_logo' => dynamicStorage('storage/app/public/business') . '/' . businessConfig('header_logo')?->value,
            ],
            paymentAmount: $deposit->amount,
            externalRedirectLink: null,
            attribute: self::ATTRIBUTE,
            attributeId: $deposit->id,
        );
        $payer = new Payer(name: $customer->first_name, email: $customer->email, phone: $customer->phone, address: '');
        $link = $this->generate_link($payer, $paymentInfo, new Receiver('receiver_name', 'example.png'));
        if (!$link) {
            throw ValidationException::withMessages(['payment_method' => translate('This payment method is not available.')]);
        }
        return $link;
    }

    /** The payment hook (tripDepositPaymentUpdate), called by the gateways. */
    public function onGatewayPaid(PaymentRequest $paymentRequest): void
    {
        // Some gateways call the hook on failure too. Only real money counts.
        if (!(int)$paymentRequest->is_paid) {
            return;
        }
        DB::transaction(function () use ($paymentRequest) {
            $deposit = TripDeposit::whereKey($paymentRequest->attribute_id)->lockForUpdate()->first();
            if (!$deposit) {
                return;
            }
            // The same payment reported twice: already applied.
            if ($deposit->payment_request_id === $paymentRequest->id
                || Transaction::where('attribute', 'trip_deposit_late_payment')->where('trx_ref_id', $paymentRequest->id)->exists()
                || MoneyBack::where('payment_request_id', $paymentRequest->id)->exists()
                || DepositCase::where('payment_request_id', $paymentRequest->id)->exists()) {
                return;
            }
            if ($deposit->status === TripDeposit::AWAITING) {
                $deposit->payment_request_id = $paymentRequest->id;
                $this->markPaid($deposit, $paymentRequest->payment_method);
                return;
            }
            // Paid after the deposit expired or the trip was cancelled, or paid twice: held, never lost.
            // The customer is told, and asks for it in the app.
            app(DepositCases::class)->open($deposit, DepositCase::LATE_PAYMENT, null, (float)$paymentRequest->payment_amount, $paymentRequest->id);
        });
    }

    protected function assertPayable(TripDeposit $deposit): void
    {
        if ($deposit->status !== TripDeposit::AWAITING) {
            throw ValidationException::withMessages(['deposit' => translate('This deposit can no longer be paid.')]);
        }
        $trip = TripRequest::whereKey($deposit->trip_request_id)->first(['id', 'current_status', 'ride_request_type']);
        $status = $trip?->current_status;
        $payable = [ACCEPTED, OUT_FOR_PICKUP];
        if ($trip?->ride_request_type == SCHEDULED) {
            $payable[] = PENDING; // paid at booking, before any driver
        }
        if (!in_array($status, $payable)) {
            throw ValidationException::withMessages(['deposit' => translate('This trip is no longer active.')]);
        }
        // A MoMo payment that started in time may still finish; a new one may not.
        if ($deposit->due_at && $deposit->due_at->isPast()) {
            throw ValidationException::withMessages(['deposit' => translate('The time to pay the deposit has run out.')]);
        }
    }

    protected function markPaid(TripDeposit $deposit, ?string $method): TripDeposit
    {
        $deposit->status = TripDeposit::PAID;
        $deposit->payment_method = $method;
        $deposit->paid_at = now();
        // Kept, to see later whether the driver came closer.
        $deposit->driver_km_paid = app(DepositCases::class)->driverKm(TripRequest::with('coordinate')->find($deposit->trip_request_id));
        $deposit->save();
        DB::afterCommit(function () use ($deposit) {
            $trip = TripRequest::with(['driver', 'customer'])->find($deposit->trip_request_id);
            if (!$trip) {
                return;
            }
            // Paid when booking: drivers see the ride now.
            if ($trip->ride_request_type == SCHEDULED && $trip->current_status == PENDING && !$trip->driver_id) {
                app(ScheduledRideService::class)->offerNow($trip);
                return;
            }
            try {
                checkReverbConnection() && CustomerDepositPaidEvent::broadcast($trip);
            } catch (Throwable) {
            }
            // Paid upfront: the driver collects nothing at the end.
            if ($deposit->isFull()) {
                // A ride for someone else: they get the driver, the car, the code and the live link.
                try {
                    app(RiderMessenger::class)->driverComing($trip);
                } catch (Throwable $e) {
                    Log::info('Rider SMS failed', ['trip' => $trip->id, 'error' => $e->getMessage()]);
                }
                $fare = getCurrencyFormat(round($deposit->amount - $this->feePart($deposit), 2));
                $later = $trip->ride_request_type == SCHEDULED && $trip->scheduled_at && Carbon::parse($trip->scheduled_at)->gt(now()->addMinutes(30));
                $locale = $trip->driver?->current_language_key;
                $later
                    ? $this->push($trip->driver, $trip, 'deposit_paid_scheduled',
                        'Ride paid in the app',
                        'The {fare} fare of the ride on {time} is paid in the app. Nothing to collect.',
                        ['fare' => $fare, 'time' => Carbon::parse($trip->scheduled_at)->format('D d M, H:i')])
                    : $this->push($trip->driver, $trip, 'deposit_paid',
                        'Ride paid: go to the pickup',
                        'The {fare} fare is paid in the app. Nothing to collect. You can set off now.',
                        ['fare' => $fare],
                        ['button' => translate(key: 'Go to pickup', locale: $locale)]);
                return;
            }
            // A scheduled ride: the driver is told, but sets off at the pickup time.
            if ($trip->ride_request_type == SCHEDULED && $trip->scheduled_at && Carbon::parse($trip->scheduled_at)->gt(now()->addMinutes(30))) {
                $this->push($trip->driver, $trip, 'deposit_paid_scheduled',
                    'Deposit received for your scheduled ride',
                    '{customer} paid the {amount} deposit for the ride on {time}.',
                    ['customer' => trim((string)$trip->customer?->first_name) ?: translate('The customer'), 'amount' => getCurrencyFormat($deposit->amount),
                        'time' => Carbon::parse($trip->scheduled_at)->format('D d M, H:i')]);
                return;
            }
            // Rings on the driver's phone (data-only push), with a button.
            $locale = $trip->driver?->current_language_key;
            $this->push($trip->driver, $trip, 'deposit_paid',
                'Deposit received: go to the pickup',
                '{customer} paid the {amount} deposit. You can set off now.',
                ['customer' => trim((string)$trip->customer?->first_name) ?: translate('The customer'), 'amount' => getCurrencyFormat($deposit->amount)],
                ['button' => translate(key: 'Go to pickup', locale: $locale)]);
        });
        return $deposit;
    }

    // ---------------------------------------------------------------- cancel

    /**
     * Whether something speaks for the customer if they cancel now, and what. The deposit is held
     * either way: the app says so before they confirm, and staff see it when they decide.
     *
     * @return array{free: bool, reason: ?string, free_until: ?Carbon}
     */
    public function cancelTerms(TripDeposit $deposit, ?TripRequest $trip = null): array
    {
        if ($deposit->status === TripDeposit::AWAITING) {
            return ['free' => true, 'reason' => 'unpaid', 'free_until' => null];
        }
        if ($deposit->status !== TripDeposit::PAID) {
            return ['free' => true, 'reason' => null, 'free_until' => null];
        }
        $freeUntil = $deposit->paid_at?->copy()->addSeconds(DepositSettings::forTrip($trip ?? $deposit->trip_request_id)['free_cancel_seconds']);
        if ($freeUntil && $freeUntil->isFuture()) {
            return ['free' => true, 'reason' => 'free_window', 'free_until' => $freeUntil];
        }
        $trip ??= TripRequest::with(['time', 'coordinate'])->find($deposit->trip_request_id);
        // The driver cancelled and E-Ride is finding another: the customer need not wait for one.
        if ($trip && !$trip->driver_id && $trip->current_status === PENDING) {
            return ['free' => true, 'reason' => 'no_driver_yet', 'free_until' => null];
        }
        // The pickup or the destination is in an area E-Ride paused for safety: the rider may cancel for free.
        if ($trip && ($c = $trip->coordinate) && $c->pickup_coordinates && $c->destination_coordinates
            && app(\Modules\ZoneManagement\Service\SafetyService::class)->areaOnTrip($c->pickup_coordinates, $c->destination_coordinates)) {
            return ['free' => true, 'reason' => 'area_paused', 'free_until' => null];
        }
        // A scheduled ride: free while no driver has taken it, and until the set time before the pickup.
        if ($trip && $trip->ride_request_type == SCHEDULED && $trip->scheduled_at) {
            if (!$trip->driver_id) {
                return ['free' => true, 'reason' => 'no_driver_yet', 'free_until' => null];
            }
            $scheduledFreeUntil = Carbon::parse($trip->scheduled_at)->subMinutes(DepositSettings::forTrip($trip)['scheduled_free_cancel_minutes']);
            if ($scheduledFreeUntil->isFuture()) {
                return ['free' => true, 'reason' => 'before_pickup', 'free_until' => $scheduledFreeUntil];
            }
        }
        if ($trip && $this->driverIsLate($deposit, $trip)) {
            return ['free' => true, 'reason' => 'driver_late', 'free_until' => null];
        }
        return ['free' => false, 'reason' => null, 'free_until' => null];
    }

    /** Past the promised arrival plus the allowance, and not at the pickup. */
    protected function driverIsLate(TripDeposit $deposit, TripRequest $trip): bool
    {
        $promised = $trip->ride_request_type == SCHEDULED && $trip->scheduled_at
            // A scheduled ride: the driver is due at the pickup time.
            ? Carbon::parse($trip->scheduled_at)->addMinutes(DepositSettings::all()['late_minutes'])
            // From when this driver accepted: a deposit that came from another driver is older.
            : $this->acceptedAt($deposit, $trip)
                ->addSeconds((int)round(((float)($trip->time?->driver_arrival_time ?? 0)) * 60))
                ->addMinutes(DepositSettings::all()['late_minutes']);
        if ($promised->isFuture()) {
            return false;
        }
        $pickup = $trip->coordinate?->pickup_coordinates;
        $location = $deposit->driver_id ? UserLastLocation::where('user_id', $deposit->driver_id)->first() : null;
        if (!$pickup || !$location) {
            return true;
        }
        return haversineDistance((float)$pickup->latitude, (float)$pickup->longitude, (float)$location->latitude, (float)$location->longitude) > self::ARRIVED_METERS;
    }

    protected function acceptedAt(TripDeposit $deposit, TripRequest $trip): Carbon
    {
        $accepted = $trip->tripStatus?->{ACCEPTED};
        $accepted = $accepted ? Carbon::parse($accepted) : null;
        return $accepted && $accepted->gt($deposit->created_at) ? $accepted : $deposit->created_at->copy();
    }

    /**
     * After a trip was cancelled. $by: customer, driver, admin or no_driver (nobody accepted in time).
     * $previousStatus is the trip's status before the cancel.
     */
    public function onTripCancelled(string $tripId, string $by, ?string $previousStatus, bool $forceFree = false): ?TripDeposit
    {
        return DB::transaction(function () use ($tripId, $by, $previousStatus, $forceFree) {
            $deposit = TripDeposit::where('trip_request_id', $tripId)->lockForUpdate()->first();
            if (!$deposit) {
                return null;
            }
            if ($deposit->status === TripDeposit::AWAITING) {
                $deposit->status = TripDeposit::EXPIRED;
                $deposit->settled_at = now();
                $deposit->note = 'Trip cancelled by the ' . $by . ' before the deposit was paid';
                $deposit->save();
                return $deposit;
            }
            if ($deposit->status !== TripDeposit::PAID) {
                return $deposit;
            }
            // Cancelled during the trip: the customer pays for the distance
            // driven, and the deposit counts toward it at payment.
            if ($previousStatus === ONGOING) {
                return $deposit;
            }
            if ($by === 'no_driver') {
                return $this->hold($deposit, DepositCase::NO_DRIVER);
            }
            if ($by !== 'customer') {
                return $this->hold($deposit, $by === 'driver' ? DepositCase::DRIVER_CANCELLED : DepositCase::ERIDE_CANCELLED);
            }
            $terms = match (true) {
                $forceFree => ['free' => true, 'reason' => 'identity_mismatch'],
                $previousStatus === PENDING => ['free' => true, 'reason' => 'no_driver_yet'],
                default => $this->cancelTerms($deposit),
            };
            return $this->hold($deposit, DepositCase::CUSTOMER_CANCELLED, $terms['free'] ? $terms['reason'] : null);
        });
    }

    /**
     * A driver dropped a ride or parcel whose deposit was paid, and E-Ride offers it to
     * others: the paid deposit moves to the new trip, so the customer pays nothing
     * again. False when there is nothing to move (the caller then has it held).
     */
    public function carryOver(string $oldTripId, TripRequest $newTrip): bool
    {
        return DB::transaction(function () use ($oldTripId, $newTrip) {
            $deposit = TripDeposit::where('trip_request_id', $oldTripId)->lockForUpdate()->first();
            if (!$deposit || $deposit->status !== TripDeposit::PAID || TripDeposit::where('trip_request_id', $newTrip->id)->exists()) {
                return false;
            }
            $deposit->update(['trip_request_id' => $newTrip->id, 'driver_id' => null,
                'note' => trim(($deposit->note ? $deposit->note . '. ' : '') . 'Moved from a trip the driver cancelled')]);
            return true;
        });
    }

    /** A paid deposit waits on this trip: a driver who cancels is replaced, and it carries over. */
    public function holdsPaid(string $tripId): bool
    {
        return TripDeposit::where('trip_request_id', $tripId)->where('status', TripDeposit::PAID)->exists();
    }

    /**
     * Gives money back to the customer: into the E-Ride wallet when they paid from it, or where the
     * admin offers it; otherwise by Mobile Money, on the list of what E-Ride has to send. A wallet
     * nobody can use is no way to give money back. Returns where it went: wallet or momo.
     */
    protected function giveBack(TripDeposit $deposit, float $amount, string $why, string $label, string $attribute = 'trip_deposit_refund', ?string $paymentRequestId = null, ?string $phone = null): string
    {
        if ($deposit->payment_method === 'wallet' && !$paymentRequestId || PaymentWays::wallet()) {
            $this->creditWallet($deposit->customer_id, $amount, $deposit->trip_request_id, $attribute, $label, $paymentRequestId);
            return 'wallet';
        }
        $customer = User::withTrashed()->find($deposit->customer_id);
        MoneyBack::create([
            'trip_request_id' => $deposit->trip_request_id,
            'deposit_id' => $deposit->id,
            'customer_id' => $deposit->customer_id,
            'payment_request_id' => $paymentRequestId,
            'amount' => $amount,
            // Fapshi does not say which number paid: the one the customer gave, else the account's.
            'phone' => $phone ?: $customer?->phone,
            'name' => trim($customer?->first_name . ' ' . $customer?->last_name) ?: null,
            'why' => $why,
            'status' => MoneyBack::PENDING,
        ]);
        return 'momo';
    }

    /** Staff sent it: the customer is told, with the reference. */
    public function markSent(MoneyBack $back, User $by, string $reference): bool
    {
        $done = MoneyBack::whereKey($back->id)->where('status', MoneyBack::PENDING)
            ->update(['status' => MoneyBack::SENT, 'reference' => $reference, 'sent_by' => $by->id, 'sent_at' => now()]);
        if ($done && ($trip = TripRequest::with('customer')->find($back->trip_request_id))) {
            $this->push($trip->customer, $trip, 'deposit_refunded', 'Your money was sent back',
                'We sent {amount} to {phone} by Mobile Money. Reference: {reference}.',
                ['amount' => getCurrencyFormat($back->amount), 'phone' => $back->phone, 'reference' => $reference]);
        }
        return (bool)$done;
    }

    /** The ride does not take place: E-Ride holds the deposit until staff decide. */
    protected function hold(TripDeposit $deposit, string $situation, ?string $hint = null): TripDeposit
    {
        $deposit->status = TripDeposit::HELD;
        $deposit->note = DepositCase::SITUATIONS[$situation];
        $deposit->save();
        app(DepositCases::class)->open($deposit, $situation, $hint);
        return $deposit;
    }

    /**
     * What staff decided about a case, moved: back to the customer, to the driver (receivable), and
     * the rest E-Ride's own. In the caller's transaction, once.
     */
    public function settleCase(DepositCase $case): void
    {
        $deposit = TripDeposit::whereKey($case->deposit_id)->lockForUpdate()->firstOrFail();
        $late = (bool)$case->payment_request_id;
        if (!$late && $deposit->status !== TripDeposit::HELD) {
            throw ValidationException::withMessages(['case' => translate('This deposit was already decided.')]);
        }
        $to = null;
        if ($case->to_customer > 0) {
            $to = $late
                ? $this->giveBack($deposit, $case->to_customer, DepositCase::SITUATIONS[$case->situation], 'Late or duplicate booking deposit payment added to customer wallet', 'trip_deposit_late_payment', $case->payment_request_id, $case->phone)
                : $this->giveBack($deposit, $case->to_customer, DepositCase::SITUATIONS[$case->situation], 'Booking deposit refunded to customer wallet', phone: $case->phone);
        }
        $this->payDriver($deposit, $case->to_driver);
        $fee = $late ? 0.0 : min($case->to_eride, $this->feePart($deposit));
        $fee > 0 && $this->bookFee($deposit, $fee);
        $this->keep($deposit, round($case->to_eride - $fee, 2));
        if ($late) {
            return;
        }
        $deposit->status = $case->to_customer + 0.009 >= $deposit->amount ? TripDeposit::REFUNDED : TripDeposit::FORFEITED;
        $deposit->refunded_to = $to;
        $deposit->refunded_amount = $case->to_customer;
        $deposit->driver_share = $case->to_driver;
        $deposit->admin_share = $case->to_eride;
        $deposit->settled_at = now();
        $deposit->save();
    }

    /** E-Ride's booking fee, kept (the trip was paid, or cancelled late). Never the driver's. */
    protected function bookFee(TripDeposit $deposit, float $fee): void
    {
        $adminId = $this->adminUserId();
        $adminAccount = $this->lockedAccount($adminId);
        $adminAccount->received_balance += $fee;
        $adminAccount->save();
        Transaction::create([
            'attribute' => 'booking_fee',
            'attribute_id' => $deposit->trip_request_id,
            'credit' => $fee,
            'balance' => $adminAccount->received_balance,
            'user_id' => $adminId,
            'account' => 'received_balance',
            'trx_type' => 'Booking fee kept by E-Ride',
        ]);
    }

    /** The driver's part of a held deposit: owed to them, like any earning. */
    protected function payDriver(TripDeposit $deposit, float $amount): void
    {
        if ($amount <= 0 || !$deposit->driver_id) {
            return;
        }
        $driverAccount = $this->lockedAccount($deposit->driver_id);
        $driverAccount->receivable_balance += $amount;
        $driverAccount->save();
        Transaction::create([
            'attribute' => 'deposit_compensation',
            'attribute_id' => $deposit->trip_request_id,
            'credit' => $amount,
            'balance' => $driverAccount->receivable_balance,
            'user_id' => $deposit->driver_id,
            'account' => 'receivable_balance',
            'trx_type' => 'Customer cancelled: deposit compensation added to driver receivable balance',
        ]);
        $adminId = $this->adminUserId();
        $adminAccount = $this->lockedAccount($adminId);
        $adminAccount->payable_balance += $amount;
        $adminAccount->save();
        Transaction::create([
            'attribute' => 'deposit_compensation',
            'attribute_id' => $deposit->trip_request_id,
            'credit' => $amount,
            'balance' => $adminAccount->payable_balance,
            'user_id' => $adminId,
            'account' => 'payable_balance',
            'trx_type' => 'Deposit compensation owed to the driver added to admin payable balance',
        ]);
    }

    /** The part of a held deposit that is E-Ride's own. */
    protected function keep(TripDeposit $deposit, float $amount): void
    {
        if ($amount <= 0) {
            return;
        }
        $adminId = $this->adminUserId();
        $adminAccount = $this->lockedAccount($adminId);
        $adminAccount->received_balance += $amount;
        $adminAccount->save();
        Transaction::create([
            'attribute' => 'deposit_commission',
            'attribute_id' => $deposit->trip_request_id,
            'credit' => $amount,
            'balance' => $adminAccount->received_balance,
            'user_id' => $adminId,
            'account' => 'received_balance',
            'trx_type' => 'Forfeited booking deposit share added to admin received balance',
        ]);
    }

    // ------------------------------------------------------------------ move

    /**
     * A move ended (completed, or cancelled once it started): the paid
     * deposit is E-Ride's booking fee. The customer pays the driver the price
     * they agreed, outside the app. Safe to call more than once.
     */
    public function keepAsBookingFee(TripRequest $trip): ?TripDeposit
    {
        return DB::transaction(function () use ($trip) {
            $deposit = TripDeposit::where('trip_request_id', $trip->id)->lockForUpdate()->first();
            if (!$deposit || $deposit->status !== TripDeposit::PAID) {
                return $deposit;
            }
            $adminId = $this->adminUserId();
            $adminAccount = $this->lockedAccount($adminId);
            $adminAccount->received_balance += $deposit->amount;
            $adminAccount->save();
            Transaction::create([
                'attribute' => 'move_booking_fee',
                'attribute_id' => $trip->id,
                'credit' => $deposit->amount,
                'balance' => $adminAccount->received_balance,
                'user_id' => $adminId,
                'account' => 'received_balance',
                'trx_type' => 'E-Ride Move booking fee added to admin received balance',
            ]);
            $deposit->status = TripDeposit::APPLIED;
            $deposit->applied_amount = $deposit->amount;
            $deposit->admin_share = $deposit->amount;
            $deposit->settled_at = now();
            $deposit->note = 'Kept as the E-Ride Move booking fee';
            $deposit->save();
            return $deposit;
        });
    }

    /**
     * "We couldn't agree": customer and driver met at the pickup but did not
     * agree on the price: the trip is cancelled, the driver released and the
     * booking fee held for staff to decide. $by: customer or driver.
     */
    public function noAgreement(TripRequest $trip, string $by): void
    {
        if (!$trip->is_move) {
            throw ValidationException::withMessages(['trip' => translate('This is not a move.')]);
        }
        $released = DB::transaction(function () use ($trip, $by) {
            $trip = TripRequest::whereKey($trip->id)->lockForUpdate()->first();
            if (!$trip || !in_array($trip->current_status, [ACCEPTED, OUT_FOR_PICKUP])) {
                throw ValidationException::withMessages(['trip' => translate('This move is no longer waiting at the pickup.')]);
            }
            $deposit = TripDeposit::where('trip_request_id', $trip->id)->lockForUpdate()->first();
            if (!$deposit || $deposit->status !== TripDeposit::PAID) {
                throw ValidationException::withMessages(['trip' => translate('The booking fee has not been paid. You can simply cancel.')]);
            }
            if (!$this->driverAtPickup($trip)) {
                throw ValidationException::withMessages(['trip' => translate('This is available once the driver has arrived at the pickup.')]);
            }
            $driverId = $trip->driver_id;
            $trip->current_status = CANCELLED;
            $trip->trip_cancellation_reason = 'No agreement on the price';
            $trip->driver_id = null;
            $trip->save();
            $trip->tripStatus()->update([CANCELLED => now()]);
            $trip->fee()->update(['cancelled_by' => $by]);
            $trip->tripNavigation()->delete();
            if ($driverId) {
                app(DriverDetailServiceInterface::class)->updateAvailability(data: [
                    'user_id' => $driverId,
                    'trip_type' => RIDE_REQUEST,
                ]);
            }
            $this->hold($deposit, DepositCase::NO_AGREEMENT);
            return $driverId;
        });

        $trip = TripRequest::with('customer')->find($trip->id);
        $driver = $released ? User::find($released) : null;
        try {
            if (checkReverbConnection()) {
                if ($by === 'customer' && $driver) {
                    CustomerTripCancelledEvent::broadcast($driver, $trip);
                } elseif ($by === 'driver') {
                    \App\Events\DriverTripCancelledEvent::broadcast($trip);
                }
            }
        } catch (Throwable) {
        }
        if ($by === 'customer' && $driver) {
            $this->push($driver, $trip, 'customer_canceled_trip',
                'No agreement: move cancelled',
                'The customer and you did not agree on the price, so the move was cancelled. You are free for new requests.');
        } elseif ($by === 'driver') {
            $this->push($trip->customer, $trip, 'move_no_agreement',
                'No agreement: move cancelled',
                'You and the driver did not agree on the price, so the move was cancelled. You can book another truck.');
        }
    }

    /** The driver's last location is at the pickup. */
    protected function driverAtPickup(TripRequest $trip): bool
    {
        $trip->loadMissing('coordinate');
        $pickup = $trip->coordinate?->pickup_coordinates;
        $location = $trip->driver_id ? UserLastLocation::where('user_id', $trip->driver_id)->first() : null;
        if (!$pickup || !$location) {
            return false;
        }
        return haversineDistance((float)$pickup->latitude, (float)$pickup->longitude, (float)$location->latitude, (float)$location->longitude) <= self::NO_AGREEMENT_METERS;
    }

    // --------------------------------------------------------------- payment

    /**
     * The deposit is the least a ride or parcel costs: a fare worked out below it (a short ride, a
     * coupon, stopped on the way) becomes the deposit, with its VAT and commission, so the driver
     * earns their usual part of it. Nothing is ever left over. Changes the trip it is given.
     */
    protected function raiseToDeposit(TripRequest $trip, TripDeposit $deposit): void
    {
        $short = round($deposit->amount - (float)$trip->paid_fare, 2);
        if ($short <= 0 || $trip->is_move || $deposit->isFull() || $deposit->status !== TripDeposit::PAID) {
            return;
        }
        $vat = (float)(get_cache('vat_percent') ?? 0);
        $commission = (float)(get_cache('trip_commission') ?? 0);
        $net = $short / (1 + $vat / 100);
        $trip->paid_fare = $deposit->amount;
        $trip->actual_fare = round((float)$trip->actual_fare + $net, 2);
        $trip->save();
        $fee = $trip->fee()->first();
        if ($fee) {
            $fee->vat_tax = round((float)$fee->vat_tax + $short - $net, 2);
            $fee->admin_commission = (float)$fee->admin_commission + $net * $commission / 100 + $short - $net;
            $fee->save();
            $trip->setRelation('fee', $fee);
        }
        $deposit->minimum_added = $short;
        $deposit->save();
    }

    /**
     * Counts the paid deposit toward the trip, as the trip is paid. Call it in
     * the payment's DB transaction: before walletTransaction for 'wallet', after
     * cashTransaction for 'cash', and before digitalPaymentTransaction for a
     * gateway. The trip's paid_fare must already include tips.
     *
     * @return float the amount of the deposit counted toward the fare
     */
    public function applyOnPayment(TripRequest $trip, string $method): float
    {
        $deposit = TripDeposit::where('trip_request_id', $trip->id)->lockForUpdate()->first();
        if (!$deposit || $deposit->status !== TripDeposit::PAID) {
            return 0;
        }
        $this->raiseToDeposit($trip, $deposit);
        // Paid upfront: E-Ride's booking fee never counts toward the fare.
        $fee = $this->feePart($deposit);
        $credit = round($deposit->amount - $fee, 2);
        $applied = round(min($credit, max(0, (float)$trip->paid_fare)), 2);
        $surplus = round($credit - $applied, 2);

        if ($method === 'wallet') {
            // Back into the wallet, then the normal wallet payment takes the
            // whole fare: the customer is charged the rest, and any surplus
            // simply stays in the wallet.
            $this->creditWallet($deposit->customer_id, $credit, $trip->id, 'trip_deposit_applied', 'Booking deposit counted toward the trip (credited for the wallet payment)');
        } else {
            if ($method === 'cash' && $applied > 0 && $trip->driver_id) {
                // The driver collected the fare minus the deposit in cash;
                // E-Ride holds the deposit and owes it to the driver.
                $driverAccount = $this->lockedAccount($trip->driver_id);
                $driverAccount->received_balance -= $applied;
                $driverAccount->receivable_balance += $applied;
                $driverAccount->save();
                Transaction::create([
                    'attribute' => 'trip_deposit_applied',
                    'attribute_id' => $trip->id,
                    'debit' => $applied,
                    'balance' => $driverAccount->received_balance,
                    'user_id' => $trip->driver_id,
                    'account' => 'received_balance',
                    'trx_type' => 'Booking deposit paid in the app: not collected in cash',
                ]);
                Transaction::create([
                    'attribute' => 'trip_deposit_applied',
                    'attribute_id' => $trip->id,
                    'credit' => $applied,
                    'balance' => $driverAccount->receivable_balance,
                    'user_id' => $trip->driver_id,
                    'account' => 'receivable_balance',
                    'trx_type' => 'Booking deposit paid in the app added to driver receivable balance',
                ]);
                $adminId = $this->adminUserId();
                $adminAccount = $this->lockedAccount($adminId);
                $adminAccount->payable_balance += $applied;
                $adminAccount->save();
                Transaction::create([
                    'attribute' => 'trip_deposit_applied',
                    'attribute_id' => $trip->id,
                    'credit' => $applied,
                    'balance' => $adminAccount->payable_balance,
                    'user_id' => $adminId,
                    'account' => 'payable_balance',
                    'trx_type' => 'Booking deposit owed to the driver added to admin payable balance',
                ]);
            }
            if ($surplus > 0) {
                // Only an upfront payment can be more than the fare in the end.
                $deposit->refunded_to = $this->giveBack($deposit, $surplus, 'The fare was lower than what was paid upfront', 'Unused part of the booking deposit refunded to customer wallet');
            }
        }

        if ($fee > 0) {
            $this->bookFee($deposit, $fee);
            $deposit->admin_share = $fee;
        }
        $deposit->status = TripDeposit::APPLIED;
        $deposit->applied_amount = $applied;
        $deposit->refunded_amount = $surplus;
        $deposit->settled_at = now();
        $deposit->note = 'Counted toward the fare (' . $method . ')';
        $deposit->save();
        return $applied;
    }

    /**
     * A ride paid upfront, or one whose booking deposit turned out to cover the whole fare (a
     * short ride, a lower final fare), once the fare is worked out (completed, or cancelled
     * during the ride): when what was paid covers it, the trip is settled at once, so nobody is
     * asked to pay again and the driver sees it paid. A fare below the deposit becomes the
     * deposit first (raiseToDeposit). Paid by Mobile Money, it is booked like a Mobile
     * Money fare; from the wallet, like a wallet fare. E-Ride's booking fee is booked apart.
     * True when it settled the trip now. Safe to call more than once.
     */
    public function settleCovered(TripRequest $trip): bool
    {
        if ($trip->payment_status == PAID) {
            return false;
        }
        $settled = DB::transaction(function () use ($trip) {
            $locked = TripRequest::whereKey($trip->id)->lockForUpdate()->first();
            if (!$locked || $locked->payment_status == PAID || !in_array($locked->current_status, [COMPLETED, CANCELLED])) {
                return null;
            }
            $deposit = TripDeposit::where('trip_request_id', $locked->id)->lockForUpdate()->first();
            if (!$deposit || $deposit->status !== TripDeposit::PAID) {
                return null;
            }
            // Worked out (a coupon or a discount may have brought it to nothing).
            if ((float)$locked->paid_fare > 0 || (float)$locked->coupon_amount > 0 || (float)$locked->discount_amount > 0) {
                $this->raiseToDeposit($locked, $deposit);
            }
            $credit = round($deposit->amount - $this->feePart($deposit), 2);
            // Not worked out yet, or more than was paid (a stop added on the way): paid the usual way.
            if ((float)$locked->paid_fare <= 0 || $credit + 0.009 < (float)$locked->paid_fare) {
                return null;
            }
            $locked->load(['customer.userAccount', 'driver.userAccount', 'fee', 'driver.driverDetails']);
            $byWallet = $deposit->payment_method === 'wallet';
            $locked->payment_method = $byWallet ? 'wallet' : ($deposit->payment_method ?: 'digital');
            $locked->payment_status = PAID;
            $locked->save();
            $ledger = new class {
                use \Modules\TransactionManagement\Traits\TransactionTrait;
            };
            if ($byWallet) {
                $this->applyOnPayment($locked, 'wallet');
                $ledger->walletTransaction($locked);
            } else {
                $this->applyOnPayment($locked, 'digital');
                $ledger->digitalPaymentTransaction($locked);
            }
            return $locked;
        });
        if (!$settled) {
            return false;
        }
        try {
            if (checkReverbConnection()) {
                \App\Events\DriverPaymentReceivedEvent::broadcast($settled);
                \App\Events\CustomerTripPaymentSuccessfulEvent::broadcast($settled);
            }
        } catch (Throwable) {
        }
        $full = (bool)TripDeposit::where('trip_request_id', $settled->id)->first()?->isFull();
        $this->push($settled->driver, $settled, 'payment_successful',
            'Ride paid in the app',
            $full ? 'The {amount} fare was paid in the app before the ride. Nothing to collect.'
                : 'The {amount} fare is covered by the deposit paid in the app. Nothing to collect.',
            ['amount' => getCurrencyFormat($settled->paid_fare)]);
        return true;
    }

    // ------------------------------------------------------------------ tick

    /** Expire unpaid deposits whose time ran out. Run by trip-deposits:tick. */
    public function tick(): array
    {
        $expired = 0;
        $waiting = 0;
        $due = TripDeposit::where('status', TripDeposit::AWAITING)->where('due_at', '<=', now())->orderBy('due_at')->limit(100)->get();
        foreach ($due as $deposit) {
            try {
                if ($this->momoStillRunning($deposit)) {
                    $waiting++;
                    continue;
                }
                $this->expire($deposit) && $expired++;
            } catch (Throwable $e) {
                Log::warning('Booking deposit expiry failed', ['deposit' => $deposit->id, 'error' => $e->getMessage()]);
            }
        }
        return ['expired' => $expired, 'waiting_for_momo' => $waiting];
    }

    /** True while a MoMo payment started in time may still land (it is checked first). */
    protected function momoStillRunning(TripDeposit $deposit): bool
    {
        $requestIds = PaymentRequest::where('attribute', self::ATTRIBUTE)->where('attribute_id', $deposit->id)->pluck('id');
        if ($requestIds->isEmpty()) {
            return false;
        }
        $open = FapshiTransaction::whereIn('payment_request_id', $requestIds)
            ->whereIn('status', FapshiTransaction::OPEN)->whereNotNull('trans_id')->get();
        foreach ($open as $tx) {
            app(FapshiPayments::class)->sync($tx, 10);
        }
        if ($deposit->fresh()->status !== TripDeposit::AWAITING) {
            return true; // it just got paid
        }
        $stillOpen = FapshiTransaction::whereIn('payment_request_id', $requestIds)
            ->whereIn('status', FapshiTransaction::OPEN)->whereNotNull('trans_id')->exists();
        return $stillOpen && $deposit->due_at->copy()->addSeconds(self::MOMO_GRACE_SECONDS)->isFuture();
    }

    /** Not paid in time: the trip is cancelled and the driver released. */
    public function expire(TripDeposit $deposit): bool
    {
        $released = DB::transaction(function () use ($deposit) {
            $deposit = TripDeposit::whereKey($deposit->id)->lockForUpdate()->first();
            if (!$deposit || $deposit->status !== TripDeposit::AWAITING) {
                return null;
            }
            $trip = TripRequest::whereKey($deposit->trip_request_id)->lockForUpdate()->first();
            $deposit->status = TripDeposit::EXPIRED;
            $deposit->settled_at = now();
            $deposit->note = 'Not paid in time';
            $deposit->save();
            if ($trip && $trip->current_status == PENDING && $trip->ride_request_type == SCHEDULED && !$trip->driver_id) {
                // Paid at booking, and never paid: the booking does not go ahead.
                $trip->current_status = CANCELLED;
                $trip->trip_cancellation_reason = 'Deposit not paid in time';
                $trip->save();
                $trip->tripStatus()->update([CANCELLED => now()]);
                $trip->fee()->update(['cancelled_by' => 'customer']);
                return [$trip->id, null, true];
            }
            if (!$trip || !in_array($trip->current_status, [ACCEPTED, OUT_FOR_PICKUP])) {
                return null;
            }
            $driverId = $trip->driver_id;
            $trip->current_status = CANCELLED;
            $trip->trip_cancellation_reason = 'Deposit not paid in time';
            $trip->driver_id = null;
            $trip->save();
            $trip->tripStatus()->update([CANCELLED => now()]);
            $trip->fee()->update(['cancelled_by' => 'customer']);
            $trip->tripNavigation()->delete();
            if ($driverId) {
                app(DriverDetailServiceInterface::class)->updateAvailability(data: [
                    'user_id' => $driverId,
                    'trip_type' => $trip->type == PARCEL ? PARCEL : ($trip->ride_request_type == SCHEDULED ? SCHEDULED : RIDE_REQUEST),
                ]);
            }
            return [$trip->id, $driverId, false];
        });
        if (!$released) {
            return false;
        }
        [$tripId, $driverId, $atBooking] = $released;
        $trip = TripRequest::with('customer')->find($tripId);
        if ($atBooking) {
            try {
                $trip && checkReverbConnection() && TripDepositExpiredEvent::broadcast($trip);
            } catch (Throwable) {
            }
            $trip && $this->push($trip->customer, $trip, 'deposit_expired',
                'Your scheduled ride was not booked',
                'The deposit was not paid in time, so the ride was not booked. You can schedule it again.');
            return true;
        }
        $driver = $driverId ? User::find($driverId) : null;
        if ($trip && $driver) {
            try {
                checkReverbConnection() && CustomerTripCancelledEvent::broadcast($driver, $trip);
            } catch (Throwable) {
            }
            // The action the driver app already handles for a customer cancel.
            $this->push($driver, $trip, 'customer_canceled_trip',
                'The customer did not confirm',
                'The deposit was not paid in time, so the trip was cancelled. You are free for new requests.');
        }
        if ($trip) {
            try {
                checkReverbConnection() && TripDepositExpiredEvent::broadcast($trip);
            } catch (Throwable) {
            }
            $trip->ride_request_type == SCHEDULED
                ? $this->push($trip->customer, $trip, 'deposit_expired',
                    'Your scheduled ride was not booked',
                    'The deposit was not paid in time, so the driver was released and the ride was not booked. You can schedule it again.')
                : $this->push($trip->customer, $trip, 'deposit_expired',
                    'Your trip was cancelled',
                    'The deposit was not paid in time, so your driver was released. You can book again.');
        }
        return true;
    }

    // ----------------------------------------------------------------- views

    /** The deposit as both apps see it, inside the trip. */
    public function present(?TripDeposit $deposit, ?TripRequest $trip = null): ?array
    {
        if (!$deposit) {
            return null;
        }
        $terms = $this->cancelTerms($deposit, $trip);
        // Paid upfront: the driver app shows "paid in the app, do not collect"; the driver sees the
        // fare only, never E-Ride's booking fee (which is not theirs).
        $forDriver = $deposit->isFull() && auth('api')->user()?->user_type === DRIVER;
        return [
            'amount' => round($forDriver ? $deposit->amount - $this->feePart($deposit) : $deposit->amount, 2),
            // deposit: the small booking deposit; full: the whole price paid upfront (fare + booking_fee).
            'kind' => $deposit->kind ?: TripDeposit::KIND_DEPOSIT,
            'booking_fee' => round($this->feePart($deposit), 2),
            'status' => $deposit->status,
            'due_at' => $deposit->due_at?->toIso8601String(),
            'paid_at' => $deposit->paid_at?->toIso8601String(),
            'payment_method' => $deposit->payment_method,
            'applied_amount' => round($deposit->applied_amount, 2),
            'refunded_amount' => round($deposit->refunded_amount, 2),
            // Where a refund went, or would go now: wallet or momo; and how far it is.
            'back_to' => $deposit->refunded_to ?: ($deposit->payment_method === 'wallet' || PaymentWays::wallet() ? 'wallet' : 'momo'),
            ...$this->presentBack($deposit),
            // The ride did not take place: what the customer can ask, and what E-Ride answered.
            'case' => auth('api')->id() === $deposit->customer_id ? app(DepositCases::class)->present(app(DepositCases::class)->latest($deposit->id)) : null,
            // The least this ride costs, and how much that added to the fare.
            'is_minimum' => !$deposit->isFull() && !($trip?->is_move ?? false),
            'minimum_added' => round((float)$deposit->minimum_added, 2),
            'driver_share' => round($deposit->driver_share, 2),
            // Cancelling now costs nothing only while it is not paid; paid, it is held and E-Ride decides.
            'cancel_is_free' => $deposit->status === TripDeposit::AWAITING,
            'cancel_free_reason' => $terms['reason'],
            'free_cancel_until' => $terms['free_until']?->toIso8601String(),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /** A refund by Mobile Money: the number, and sent or not. Only for the customer's own eyes. */
    protected function presentBack(TripDeposit $deposit): array
    {
        $back = $deposit->refunded_to === 'momo' && auth('api')->id() === $deposit->customer_id
            ? MoneyBack::where('deposit_id', $deposit->id)->latest()->first() : null;
        return $back ? ['back_status' => $back->status, 'back_phone' => $back->phone, 'back_reference' => $back->reference] : [];
    }

    // --------------------------------------------------------------- helpers

    public function isStoreOrderTrip(TripRequest $trip): bool
    {
        return StoreOrder::where('trip_request_id', $trip->id)->exists();
    }

    protected function adminUserId(): string
    {
        return User::where('user_type', ADMIN_USER_TYPES[0])->value('id');
    }

    protected function lockedAccount(string $userId): UserAccount
    {
        $account = UserAccount::where('user_id', $userId)->lockForUpdate()->first();
        if (!$account) {
            $account = UserAccount::create(['user_id' => $userId]);
            $account = UserAccount::whereKey($account->id)->lockForUpdate()->first();
        }
        return $account;
    }

    protected function creditWallet(string $userId, float $amount, string $tripId, string $attribute, string $label, ?string $reference = null): void
    {
        $account = $this->lockedAccount($userId);
        $account->wallet_balance += $amount;
        $account->save();
        Transaction::create([
            'attribute' => $attribute,
            'attribute_id' => $tripId,
            'credit' => $amount,
            'balance' => $account->wallet_balance,
            'user_id' => $userId,
            'account' => 'wallet_balance',
            'trx_ref_id' => $reference,
            'trx_type' => $label,
        ]);
    }

    /** A push about a deposit, for DepositCases. $said: the staff's own words, added as they are. */
    public function tell(?User $user, TripRequest $trip, string $action, string $title, string $body, array $replace = [], array $extra = [], string $said = ''): void
    {
        $this->push($user, $trip, $action, $title, $body, $replace, $extra, $said);
    }

    protected function push(?User $user, TripRequest $trip, string $action, string $title, string $body, array $replace = [], array $extra = [], string $said = ''): void
    {
        if (!$user?->fcm_token) {
            return;
        }
        try {
            $locale = $user->current_language_key;
            sendDeviceNotification(
                fcm_token: $user->fcm_token,
                title: translate(key: $title, replace: $replace, locale: $locale),
                description: translate(key: $body, replace: $replace, locale: $locale) . $said,
                status: 1,
                ride_request_id: $trip->id,
                type: $trip->type,
                notification_type: $trip->type == PARCEL ? 'parcel' : 'trip',
                action: $action,
                user_id: $user->id,
                notificationData: $extra ? ['extra' => $extra] : [],
            );
        } catch (Throwable $e) {
            Log::warning('Booking deposit push failed', ['trip' => $trip->id, 'action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
