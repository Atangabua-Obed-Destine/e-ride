<?php

namespace Modules\TripManagement\Http\Controllers\Api;

use App\Events\CustomerTripPaymentSuccessfulEvent;
use App\Events\DriverPaymentReceivedEvent;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\Gateways\Library\Payer;
use Modules\Gateways\Library\Payment as PaymentInfo;
use Modules\Gateways\Library\Receiver;
use Modules\Gateways\Traits\Payment;
use Modules\TransactionManagement\Traits\TransactionTrait;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;
use Modules\TripManagement\Service\TripDepositService;
use Modules\UserManagement\Service\Interfaces\DriverDetailServiceInterface;
use Modules\UserManagement\Lib\LevelHistoryManagerTrait;
use Modules\UserManagement\Lib\LevelUpdateCheckerTrait;


class PaymentController extends Controller
{
    use TransactionTrait, Payment, LevelHistoryManagerTrait, LevelUpdateCheckerTrait;

    protected $tripRequestservice;
    protected $driverDetailService;


    public function __construct(
        TripRequestServiceInterface $tripRequestservice,
        DriverDetailServiceInterface $driverDetailService,
    )
    {
        $this->tripRequestservice = $tripRequestservice;
        $this->driverDetailService = $driverDetailService;
    }

    public function payment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'payment_method' => 'required|in:wallet,cash'
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 400);
        }
        $trip = $this->tripRequestservice->findOne(id: $request->trip_request_id, relations: ['customer.userAccount', 'driver.userAccount', 'fee', 'driver.driverDetails']);
        if (!$trip) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        // E-Ride Move: the price is paid to the driver in person.
        if ($trip->is_move) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'move', 'message' => translate('A move is paid to the driver in person.')]]), 403);
        }
        if ($trip->payment_status == PAID) {

            return response()->json(responseFormatter(DEFAULT_PAID_200));
        }
        // Ways to pay turned off by the admin. A trip booked with cash before cash was
        // turned off can still be settled in cash, so its driver is never stuck.
        $method = $request->payment_method;
        $bookedWithCash = $method === 'cash' && $trip->payment_method === 'cash';
        if (!\Modules\TripManagement\Lib\PaymentWays::allows($method) && !$bookedWithCash) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'payment_method', 'message' => \Modules\TripManagement\Lib\PaymentWays::refusal($method)]]), 403);
        }

        $tips = 0;
        if (!is_null($request->tips) && $request->payment_method == 'wallet') {
            $tips = $request->tips;
        }
        $deposits = app(TripDepositService::class);
        if ($request->payment_method == 'wallet') {
            // The paid booking deposit goes back into the wallet for this payment.
            $due = $deposits->amountDue($trip, $trip->paid_fare + $tips);
            if (($trip->customer->userAccount->wallet_balance ?? 0) + $due['deposit'] + 0.00001 < $trip->paid_fare + $tips) {
                return response()->json(responseFormatter(INSUFFICIENT_FUND_403), 403);
            }
        }
        DB::beginTransaction();
        // Read again under the row lock: a Mobile Money payment may have just
        // settled this trip (FapshiPayments locks the same row).
        if (\Modules\TripManagement\Entities\TripRequest::whereKey($trip->id)->lockForUpdate()->value('payment_status') == PAID) {
            DB::rollBack();
            return response()->json(responseFormatter(DEFAULT_PAID_200));
        }
        $feeAttributes['tips'] = $tips;

        $data = [
            'tips' => $tips,
            'payment_method' => $request->payment_method,
            'paid_fare' => $trip->paid_fare + $tips,
            'payment_status' => PAID
        ];
        $trip->fee()->update($feeAttributes);
        $trip = $this->tripRequestservice->update(id: $request->trip_request_id, data: $data);
        if ($request->payment_method == 'wallet') {
            $method = '_wallet_balance';
            $deposits->applyOnPayment($trip, 'wallet');
            $this->walletTransaction($trip);
        } // driver only make cash payment
        elseif ($request->payment_method == 'cash') {
            $method = '_cash';
            $this->cashTransaction($trip);
            // The driver collected the fare minus the deposit paid in the app.
            $deposits->applyOnPayment($trip, 'cash');
        }

        $this->customerLevelUpdateChecker($trip->customer);
        DB::commit();
        $tripType = ($trip->ride_request_type ?? 'regular') === 'regular' ? 'regular_trip' : 'schedule_trip';
        $push = getNotification('payment_successful', type: $tripType);
        sendDeviceNotification(
            fcm_token: auth('api')->user()->user_type == 'customer' ? $trip->driver->fcm_token : $trip->customer->fcm_token,
            title: translate(key: $push['title'], locale: $trip?->driver?->current_language_key),
            description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, paidAmount: getCurrencyFormat($trip->paid_fare), methodName: translate(key: $method, locale: $trip?->driver?->current_language_key), locale: $trip?->driver?->current_language_key),
            status: $push['status'],
            ride_request_id: $trip->id,
            type: $trip->type,
            notification_type: $trip->type == 'parcel' ? 'parcel' : 'trip',
            action: $push['action'],
            user_id: $trip->driver->id
        );

        $pushTips = getNotification("tips_from_customer");
        if ($trip->tips > 0) {
            sendDeviceNotification(
                fcm_token: $trip->driver->fcm_token,
                title: translate(key: $pushTips['title'], locale: $trip->driver->current_language_key),
                description: textVariableDataFormat(value: $pushTips['description'], tipsAmount: getCurrencyFormat($trip->tips), tripId: $trip->ref_id, customerName: $trip->customer->first_name . ' ' . $trip->customer->last_name, locale: $trip->driver->current_language_key),
                status: $push['status'],
                ride_request_id: $trip->id,
                notification_type: 'trip',
                action: $push['action'],
                user_id: $trip->driver->id,
            );
        }

        $this->driverDetailService->pauseIfCashInHandLimitExceeded($trip);

        if (checkReverbConnection()) {
            try {
                DriverPaymentReceivedEvent::broadcast($trip);
                CustomerTripPaymentSuccessfulEvent::broadcast($trip);
            } catch (Exception $exception) {

            }
        }


        return response()->json(responseFormatter(DEFAULT_UPDATE_200));
    }


    public function digitalPayment(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'payment_method' => 'required|in:fapshi,ssl_commerz,stripe,paypal,razor_pay,paystack,senang_pay,paymob_accept,flutterwave,paytm,paytabs,liqpay,mercadopago,bkash,fatoorah,xendit,amazon_pay,iyzi_pay,hyper_pay,foloosi,ccavenue,pvit,moncash,thawani,tap,viva_wallet,hubtel,maxicash,esewa,swish,momo,payfast,worldpay,sixcash,ssl_commerz,stripe,paypal,razor_pay,paystack,senang_pay,paymob_accept,flutterwave,paytm,paytabs,liqpay,mercadopago,bkash,fatoorah,xendit,amazon_pay,iyzi_pay,hyper_pay,foloosi,ccavenue,pvit,moncash,thawani,tap,viva_wallet,hubtel,maxicash,esewa,swish,momo,payfast,worldpay,sixcash'
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 400);
        }
        $trip = $this->tripRequestservice->findOne(id: $request->trip_request_id, relations: ['customer.userAccount', 'fee', 'time', 'driver']);
        if (!$trip) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        // E-Ride Move: the price is paid to the driver in person.
        if ($trip->is_move) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'move', 'message' => translate('A move is paid to the driver in person.')]]), 403);
        }
        if ($trip->payment_status == PAID) {

            return response()->json(responseFormatter(DEFAULT_PAID_200));
        }
        $tips = $request->tips;
        $feeAttributes['tips'] = $tips;

        $trip->fee()->update($feeAttributes);

        // The way to pay changes only once Mobile Money succeeds (TripRequestUpdate):
        // a failed attempt must not take away cash from a trip booked with cash.
        $data = [
            'tips' => $tips,
        ];


        $trip = $this->tripRequestservice->update(id: $request->trip_request_id, data: $data);
        $due = app(TripDepositService::class)->amountDue($trip, $trip->paid_fare + $tips);
        if ($due['applied'] > 0 && $due['due'] <= 0) {
            // The deposit covers the whole fare: nothing to charge.
            return $this->payWithDepositOnly($trip, (float)$tips);
        }
        $paymentAmount = $due['due'];
        $customer = $trip->customer;
        $payer = new Payer(
            name: $customer?->first_name,
            email: $customer->email,
            phone: $customer->phone,
            address: ''
        );

        $businessLogo = dynamicStorage('storage/app/public/business') . '/' . businessConfig('header_logo')?->value ?? '';
        $businessName = businessConfig('business_name')?->value;

        $additionalData = [
            'business_name' => $businessName,
            'business_logo' => $businessLogo
        ];

        //hook is look for a autoloaded function to perform action after payment
        $paymentInfo = new PaymentInfo(
            hook: 'tripRequestUpdate',
            currencyCode: businessConfig('currency_code')?->value ?? 'USD',
            paymentMethod: $request->payment_method,
            paymentPlatform: 'mono',
            payerId: $customer->id,
            receiverId: '100',
            additionalData: $additionalData,
            paymentAmount: $paymentAmount,
            externalRedirectLink: null,
            attribute: 'order',
            attributeId: $request->trip_request_id
        );
        $receiverInfo = new Receiver('receiver_name', 'example.png');
        $redirectLink = $this->generate_link($payer, $paymentInfo, $receiverInfo);

        return redirect($redirectLink);
    }

    /**
     * The booking deposit covers the fare (a coupon, a short trip): settle it
     * like a wallet payment, with the deposit credited back first, so any
     * unused part simply stays in the customer's wallet.
     */
    protected function payWithDepositOnly($trip, float $tips)
    {
        $already = false;
        DB::transaction(function () use (&$trip, $tips, &$already) {
            // The payment page loaded twice at once (a reload, a double tap): the
            // second one finds it paid and does not move the money again.
            $fresh = DB::table('trip_requests')->where('id', $trip->id)->lockForUpdate()->first(['payment_status']);
            if (($fresh->payment_status ?? null) == PAID) {
                $already = true;
                return;
            }
            $trip = $this->tripRequestservice->update(id: $trip->id, data: [
                'payment_method' => 'wallet',
                'paid_fare' => $trip->paid_fare + $tips,
                'payment_status' => PAID,
            ]);
            $trip->load(['customer.userAccount', 'driver.userAccount', 'fee']);
            app(TripDepositService::class)->applyOnPayment($trip, 'wallet');
            $this->walletTransaction($trip);
        });
        if ($already) {
            return redirect()->route('payment-success');
        }
        if (checkReverbConnection()) {
            try {
                DriverPaymentReceivedEvent::broadcast($trip);
                CustomerTripPaymentSuccessfulEvent::broadcast($trip);
            } catch (Exception $exception) {
            }
        }
        return redirect()->route('payment-success');
    }
}
