<?php

namespace Modules\TripManagement\Http\Controllers\Api\Customer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Modules\TripManagement\Entities\MoneyBack;
use Modules\TripManagement\Entities\TripDeposit;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Service\DepositCases;
use Modules\TripManagement\Service\TripDepositService;
use Throwable;

/** The customer pays the booking deposit after a driver accepts. */
class TripDepositController extends Controller
{
    public function __construct(protected TripDepositService $deposits)
    {
    }

    /** The deposit of one of the customer's trips (status, time left, cancel terms). */
    public function show(string $tripId): JsonResponse
    {
        $trip = $this->ownTrip($tripId);
        if (!$trip) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        return response()->json(responseFormatter(DEFAULT_200, [
            'trip_id' => $trip->id,
            'trip_status' => $trip->current_status,
            'deposit' => $this->deposits->present($trip->deposit, $trip),
        ]));
    }

    public function payWithWallet(string $tripId): JsonResponse
    {
        $trip = $this->ownTrip($tripId);
        if (!$trip?->deposit) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        // Ways to pay: the admin may turn the wallet off.
        if (!\Modules\TripManagement\Lib\PaymentWays::wallet()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'payment_method', 'message' => \Modules\TripManagement\Lib\PaymentWays::refusal('wallet')]]), 403);
        }
        try {
            $deposit = $this->deposits->payWithWallet($trip->deposit, auth('api')->user());
        } catch (ValidationException $e) {
            return $this->problem($e);
        }
        return response()->json(responseFormatter(DEFAULT_200, [
            'trip_id' => $trip->id,
            'deposit' => $this->deposits->present($deposit, $trip),
        ]));
    }

    /** Where to send money back: the customer's own Mobile Money number, until it was sent. */
    public function moneyBackNumber(Request $request, string $tripId): JsonResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:20', 'regex:/^(\+?237)?6[0-9 ]{8,12}$/']]);
        $phone = '+237' . substr(preg_replace('/\D/', '', $data['phone']), -9);
        $trip = $this->ownTrip($tripId);
        $back = $trip ? MoneyBack::where('trip_request_id', $trip->id)->where('customer_id', auth('api')->id())->where('status', MoneyBack::PENDING)->latest()->first() : null;
        if (!$back || strlen($phone) !== 13) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'phone', 'message' => $back ? translate('Enter a Mobile Money number with 9 digits.') : translate('This money was already sent.')]]), 403);
        }
        // Only while it is still waiting: the number staff read must be the one the money goes to.
        $changed = MoneyBack::whereKey($back->id)->where('status', MoneyBack::PENDING)->update(['phone' => $phone]);
        return response()->json(responseFormatter($changed ? DEFAULT_UPDATE_200 : DEFAULT_400, ['phone' => $phone]), $changed ? 200 : 403);
    }

    /** The ride did not take place: the customer asks for the deposit, and E-Ride decides. */
    public function askBack(Request $request, string $tripId, DepositCases $cases): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|max:40',
            'comment' => 'nullable|string|max:500',
            'phone' => ['nullable', 'string', 'max:20', 'regex:/^(\+?237)?6[0-9 ]{8,12}$/'],
        ]);
        $phone = empty($data['phone']) ? null : '+237' . substr(preg_replace('/\D/', '', $data['phone']), -9);
        $trip = $this->ownTrip($tripId);
        $case = $trip?->deposit ? $cases->latest($trip->deposit->id) : null;
        if (!$case) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        try {
            $cases->ask($case, $data['reason'], $data['comment'] ?? null, $phone);
        } catch (ValidationException $e) {
            return $this->problem($e);
        }
        return response()->json(responseFormatter(DEFAULT_200, [
            'trip_id' => $trip->id,
            'deposit' => $this->deposits->present($trip->deposit->fresh(), $trip),
        ]));
    }

    /** A link for the app's payment webview, for a gateway (MoMo through Fapshi). */
    public function payUrl(Request $request, string $tripId): JsonResponse
    {
        $data = $request->validate(['payment_method' => 'required|string|max:40']);
        $trip = $this->ownTrip($tripId);
        $deposit = $trip?->deposit;
        if (!$deposit) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        if ($deposit->status !== TripDeposit::AWAITING) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [[
                'error_code' => 'deposit',
                'message' => translate('This deposit can no longer be paid.'),
            ]]), 403);
        }
        return response()->json(responseFormatter(DEFAULT_200, [
            'pay_url' => $this->deposits->payUrl($deposit, $data['payment_method']),
        ]));
    }

    /** Opened in the app's webview (signed link, no auth header there). */
    public function pay(Request $request, TripDeposit $deposit): RedirectResponse
    {
        if ($deposit->status !== TripDeposit::AWAITING) {
            return redirect()->route($deposit->status === TripDeposit::PAID ? 'payment-success' : 'payment-fail');
        }
        try {
            return redirect($this->deposits->paymentLink($deposit, (string)$request->query('payment_method', '')));
        } catch (Throwable) {
            return redirect()->route('payment-fail');
        }
    }

    protected function ownTrip(string $tripId): ?TripRequest
    {
        return TripRequest::with(['deposit', 'time', 'coordinate'])
            ->whereKey($tripId)
            ->where('customer_id', auth('api')->id())
            ->first();
    }

    protected function problem(ValidationException $e): JsonResponse
    {
        return response()->json(responseFormatter(DEFAULT_400, errors: [[
            'error_code' => 'deposit',
            'message' => collect($e->errors())->flatten()->first(),
        ]]), 403);
    }
}
