<?php

namespace Modules\TripManagement\Service;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\AdminModule\Entities\AdminNotification;
use Modules\TripManagement\Entities\DepositCase;
use Modules\TripManagement\Entities\MoneyBack;
use Modules\TripManagement\Entities\TripDeposit;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Lib\DepositSettings;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Entities\UserLastLocation;

/**
 * Deposits of rides that did not take place (E-Ride, 2026-12-24): never given back, nor paid to the
 * driver, by themselves. E-Ride holds the money and keeps what happened (who cancelled, when, whether
 * the driver was coming); the customer asks for it in the app; staff decide: back to the customer,
 * shared with the driver, or kept. The money itself moves in TripDepositService::settleCase.
 */
class DepositCases
{
    /** Held: a case, with the facts as they are now. Called in the deposit's transaction. */
    public function open(TripDeposit $deposit, string $situation, ?string $hint = null, ?float $amount = null, ?string $paymentRequestId = null): DepositCase
    {
        $trip = TripRequest::with(['time', 'coordinate', 'tripStatus'])->find($deposit->trip_request_id);
        $case = DepositCase::create([
            'trip_request_id' => $deposit->trip_request_id,
            'deposit_id' => $deposit->id,
            'payment_request_id' => $paymentRequestId,
            'customer_id' => $deposit->customer_id,
            'driver_id' => $deposit->driver_id,
            'amount' => $amount ?? $deposit->amount,
            'situation' => $situation,
            'hint' => $hint,
            'facts' => $this->facts($deposit, $trip),
            'status' => DepositCase::OPEN,
        ]);
        DB::afterCommit(fn() => $this->tellHeld($case));
        return $case;
    }

    /** What staff need to judge fairly, kept as it was: positions and times are gone a minute later. */
    protected function facts(TripDeposit $deposit, ?TripRequest $trip): array
    {
        $seen = $deposit->driver_id ? UserLastLocation::where('user_id', $deposit->driver_id)->first() : null;
        $accepted = $trip?->tripStatus?->accepted;
        $before = $trip ? TripRequest::with('driver:id,first_name,last_name,phone')->where('rebooked_to', $trip->id)->latest()->first(['id', 'ref_id', 'driver_id', 'trip_cancellation_reason']) : null;
        return array_filter([
            'accepted_at' => $accepted ? Carbon::parse($accepted)->toDateTimeString() : null,
            'paid_at' => $deposit->paid_at?->toDateTimeString(),
            'closed_at' => now()->toDateTimeString(),
            'promised_minutes' => $trip?->time?->driver_arrival_time !== null ? (int)ceil((float)$trip->time->driver_arrival_time) : null,
            'km_paid' => $deposit->driver_km_paid,
            'km_closed' => $this->driverKm($trip, $seen),
            'driver_seen_at' => $seen?->updated_at?->toDateTimeString(),
            'cancel_reason' => $trip?->trip_cancellation_reason ?: null,
            // The driver who had it before, and cancelled.
            'before' => $before ? ['trip' => $before->ref_id, 'trip_id' => $before->id, 'driver_id' => $before->driver_id, 'reason' => $before->trip_cancellation_reason,
                'driver' => trim($before->driver?->first_name . ' ' . $before->driver?->last_name) ?: null] : null,
        ], fn($v) => $v !== null);
    }

    /** From the driver's last position to the pickup, in km. */
    public function driverKm(?TripRequest $trip, ?UserLastLocation $seen = null): ?float
    {
        $pickup = $trip?->coordinate?->pickup_coordinates;
        $seen ??= $trip?->driver_id ? UserLastLocation::where('user_id', $trip->driver_id)->first() : null;
        if (!$pickup || !$seen?->latitude) {
            return null;
        }
        return round(haversineDistance((float)$pickup->latitude, (float)$pickup->longitude, (float)$seen->latitude, (float)$seen->longitude) / 1000, 3);
    }

    // ----------------------------------------------------------- the customer

    public function latest(string $depositId): ?DepositCase
    {
        return DepositCase::where('deposit_id', $depositId)->latest()->orderByDesc('id')->first();
    }

    public function askUntil(DepositCase $case): Carbon
    {
        return $case->created_at->copy()->addDays(DepositSettings::all()['ask_days']);
    }

    /** The case as its customer sees it. */
    public function present(?DepositCase $case): ?array
    {
        if (!$case) {
            return null;
        }
        $canAsk = $case->isOpen() && !$case->asked_at && $this->askUntil($case)->isFuture();
        return [
            'status' => $case->status,
            // A driver had cancelled and none had taken it since: it is not their change of mind.
            'situation' => $case->situation === DepositCase::CUSTOMER_CANCELLED && $case->hint === 'no_driver_yet' ? 'search_stopped' : $case->situation,
            'amount' => round($case->amount, 2),
            'can_ask' => $canAsk,
            'ask_until' => $this->askUntil($case)->toIso8601String(),
            'asked_at' => $case->asked_at?->toIso8601String(),
            'reason' => $case->reason ? translate(DepositCase::REASONS[$case->reason] ?? $case->reason) : null,
            'reasons' => $canAsk ? array_map(fn($key) => ['key' => $key, 'label' => translate(DepositCase::REASONS[$key])], $case->reasonKeys()) : [],
            'phone' => $case->phone ?: $case->customer?->phone,
            'to_customer' => round($case->to_customer, 2),
            'note' => $case->note,
            'decided_at' => $case->decided_at?->toIso8601String(),
        ];
    }

    /** The customer asks for the deposit. @throws ValidationException */
    public function ask(DepositCase $case, string $reason, ?string $comment, ?string $phone): DepositCase
    {
        if (!in_array($reason, $case->reasonKeys(), true)) {
            throw ValidationException::withMessages(['reason' => translate('Choose what happened.')]);
        }
        if ($reason === 'other' && trim((string)$comment) === '') {
            throw ValidationException::withMessages(['comment' => translate('Tell us what happened.')]);
        }
        if ($case->isOpen() && !$case->asked_at && $this->askUntil($case)->isPast()) {
            throw ValidationException::withMessages(['reason' => translate('The time to ask for this deposit is over. You can still write to E-Ride support.')]);
        }
        $asked = DepositCase::whereKey($case->id)->where('status', DepositCase::OPEN)->whereNull('asked_at')->update([
            'asked_at' => now(), 'reason' => $reason, 'comment' => mb_substr(trim((string)$comment), 0, 500) ?: null, 'phone' => $phone ?: $case->customer?->phone,
        ]);
        $case->refresh();
        if ($asked) {
            AdminNotification::create(['model' => 'trip_request', 'model_id' => $case->trip_request_id, 'message' => 'a_customer_asks_for_a_deposit_back']);
        } elseif (!$case->asked_at) {
            throw ValidationException::withMessages(['reason' => translate('E-Ride has already decided about this deposit. Write to E-Ride support if you do not agree.')]);
        }
        return $case; // asked twice (a lost answer, two taps): the first one stands
    }

    // ------------------------------------------------------------------ staff

    /** What E-Ride would normally do: [to the customer, to the driver]. Staff may change it. */
    public function suggest(DepositCase $case): array
    {
        $forCustomer = $case->hint || in_array($case->situation, [DepositCase::DRIVER_CANCELLED, DepositCase::NO_DRIVER, DepositCase::ERIDE_CANCELLED, DepositCase::LATE_PAYMENT], true);
        if ($forCustomer) {
            return [round($case->amount, 2), 0.0];
        }
        $deposit = $case->deposit;
        if ($deposit?->isFull()) {
            // Paid upfront and cancelled late: E-Ride's booking fee is kept, the fare goes back.
            return [round($case->amount - app(TripDepositService::class)->feePart($deposit), 2), 0.0];
        }
        return [0.0, $this->driverPart($case)];
    }

    /** The driver's part when a deposit is shared: the rest is E-Ride's (settings). */
    public function driverPart(DepositCase $case): float
    {
        if (!$case->driver_id || $case->payment_request_id || $case->deposit?->isFull()) {
            return 0.0;
        }
        return round($case->amount * (100 - DepositSettings::forTrip($case->trip_request_id)['admin_share_percent']) / 100, 2);
    }

    /**
     * E-Ride decides: so much back to the customer, so much to the driver, the rest stays with E-Ride.
     * @throws ValidationException
     */
    public function decide(DepositCase $case, User $by, float $toCustomer, float $toDriver, ?string $note): DepositCase
    {
        $toCustomer = round($toCustomer, 2);
        $toDriver = round($toDriver, 2);
        $note = mb_substr(trim((string)$note), 0, 500) ?: null;
        $case = DB::transaction(function () use ($case, $by, $toCustomer, $toDriver, $note) {
            $case = DepositCase::whereKey($case->id)->lockForUpdate()->firstOrFail();
            if (!$case->isOpen()) {
                throw ValidationException::withMessages(['case' => translate('This deposit was already decided.')]);
            }
            if ($toCustomer < 0 || $toDriver < 0 || $toCustomer + $toDriver > $case->amount + 0.009) {
                throw ValidationException::withMessages(['to_customer' => translate('The two amounts cannot be more than the deposit.')]);
            }
            if ($toDriver > 0 && !$case->driver_id) {
                throw ValidationException::withMessages(['to_driver' => translate('No driver had this trip.')]);
            }
            if ($case->asked_at && $toCustomer < 0.01 && !$note) {
                throw ValidationException::withMessages(['note' => translate('Tell the customer why the deposit is not given back.')]);
            }
            $case->fill(['status' => DepositCase::DECIDED, 'to_customer' => $toCustomer, 'to_driver' => $toDriver, 'to_eride' => round($case->amount - $toCustomer - $toDriver, 2),
                'note' => $note, 'decided_by' => $by->id, 'decided_at' => now()])->save();
            app(TripDepositService::class)->settleCase($case);
            return $case;
        });
        $this->tellDecided($case);
        return $case;
    }

    /** For staff: how often this driver and this customer were in such a case. */
    public function history(DepositCase $case): array
    {
        $since = now()->subDays(90);
        return [
            'customer_asked' => DepositCase::where('customer_id', $case->customer_id)->whereKeyNot($case->id)->whereNotNull('asked_at')->where('created_at', '>=', $since)->count(),
            'customer_given' => DepositCase::where('customer_id', $case->customer_id)->whereKeyNot($case->id)->where('to_customer', '>', 0)->where('created_at', '>=', $since)->count(),
            'driver_cases' => $case->driver_id ? DepositCase::where('driver_id', $case->driver_id)->whereKeyNot($case->id)->where('created_at', '>=', $since)->count() : 0,
            'driver_blamed' => $case->driver_id ? DepositCase::where('driver_id', $case->driver_id)->whereKeyNot($case->id)->whereNotNull('asked_at')->where('to_customer', '>', 0)->where('created_at', '>=', $since)->count() : 0,
        ];
    }

    /** Waiting for staff: asked for, or nobody asked and the time to ask is over. */
    public static function toDecide(): \Illuminate\Database\Eloquent\Builder
    {
        return DepositCase::query()->where('status', DepositCase::OPEN)
            ->where(fn($q) => $q->whereNotNull('asked_at')->orWhere('created_at', '<', now()->subDays(DepositSettings::all()['ask_days'])));
    }

    // ------------------------------------------------------------- the messages

    protected function tellHeld(DepositCase $case): void
    {
        [$title, $body] = match ($case->situation) {
            DepositCase::NO_DRIVER => ['No driver for your ride', 'No driver could take your ride, so it was cancelled. Open the trip to ask for your {amount} deposit back.'],
            DepositCase::DRIVER_CANCELLED => ['Your driver cancelled', 'Open the trip to ask for your {amount} deposit back, or to report the driver.'],
            DepositCase::ERIDE_CANCELLED => ['E-Ride cancelled your trip', 'Open the trip to ask for your {amount} deposit back.'],
            DepositCase::LATE_PAYMENT => ['We received your payment too late', 'Your {amount} arrived after the trip was closed. Open the trip to ask for it back.'],
            DepositCase::NO_AGREEMENT => ['Move cancelled', 'E-Ride holds your {amount} booking fee. If the driver did something wrong, open the trip and tell us.'],
            default => ['Trip cancelled', 'E-Ride holds your {amount} deposit. If the driver did something wrong, open the trip and tell us: we check and answer you.'],
        };
        $this->push($case, 'deposit_held', $title, $body, ['amount' => getCurrencyFormat($case->amount)]);
    }

    protected function tellDecided(DepositCase $case): void
    {
        $why = $case->note ? ' ' . $case->note : '';
        if ($case->to_customer > 0) {
            $byMomo = MoneyBack::where('deposit_id', $case->deposit_id)->where('status', MoneyBack::PENDING)->exists();
            $this->push($case, 'deposit_answer', 'E-Ride checked your trip', ($byMomo
                ? 'We are sending your {amount} back by Mobile Money.' : 'Your {amount} is back in your E-Ride wallet.'), ['amount' => getCurrencyFormat($case->to_customer)], $why);
        } elseif ($case->asked_at) {
            $this->push($case, 'deposit_answer', 'E-Ride checked your trip', 'The {amount} deposit is not given back.', ['amount' => getCurrencyFormat($case->amount)], $why);
        }
        if ($case->to_driver > 0) {
            $this->push($case, 'deposit_compensation', 'You earned {amount} for this cancellation',
                'The customer cancelled after paying the deposit. {amount} was added to your wallet.', ['amount' => getCurrencyFormat($case->to_driver)], '', User::find($case->driver_id));
        }
    }

    /** $said: words of the staff, sent as they are. */
    protected function push(DepositCase $case, string $action, string $title, string $body, array $replace, string $said = '', ?User $to = null): void
    {
        $trip = TripRequest::with('customer')->find($case->trip_request_id);
        if ($trip) {
            app(TripDepositService::class)->tell($to ?? $trip->customer, $trip, $action, $title, $body, $replace, [], $said);
        }
    }
}
