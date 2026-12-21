<?php

namespace Modules\Gateways\Traits;

use InvalidArgumentException;
use Modules\Gateways\Entities\PaymentRequest;

trait Payment
{
    public function generate_link(object $payer, object $paymentInfo, Object $receiver)
    {
        if ($paymentInfo->getPaymentAmount() === 0) {
            throw new InvalidArgumentException('Payment amount can not be 0');
        }

        if (!in_array(strtoupper($paymentInfo->getCurrencyCode()), array_column(CURRENCIES, 'code'))) {
            throw new InvalidArgumentException('Need a valid currency code');
        }

        if (!in_array($paymentInfo->getPaymentMethod(), array_column(PAYMENT_METHODS, 'key'))) {
            throw new InvalidArgumentException('Need a valid payment gateway');
        }

        if (!is_array($paymentInfo->getAdditionalData())) {
            throw new InvalidArgumentException('Additional data should be in a valid array');
        }

        // Mobile Money: a second Pay tap for the same thing (often a retry after the
        // phone lost the network) used to open a brand-new payment, so a customer
        // who had already approved the first prompt could be charged twice. Reuse
        // the open one instead: its checkout first checks whether it was paid
        // already, then hands back the same link.
        if ($paymentInfo->getPaymentMethod() === 'fapshi' && $paymentInfo->getHook() && $paymentInfo->getAttributeId()) {
            $lock = 'eride:paylink:' . md5($paymentInfo->getHook() . ':' . $paymentInfo->getAttributeId());
            $got = \Illuminate\Support\Facades\DB::selectOne('SELECT GET_LOCK(?, 10) AS l', [$lock]);
            try {
                $open = PaymentRequest::where('payment_method', 'fapshi')
                    ->where('hook', $paymentInfo->getHook())
                    ->where('attribute_id', $paymentInfo->getAttributeId())
                    ->where('payer_id', $paymentInfo->getPayerId())
                    ->where('payment_amount', $paymentInfo->getPaymentAmount())
                    ->where('is_paid', 0)
                    ->where('created_at', '>', now()->subHours(\Modules\Gateways\Services\FapshiClient::LINK_LIFETIME_HOURS - 1))
                    ->latest()
                    ->first();
                if ($open) {
                    $open->additional_data = json_encode($paymentInfo->getAdditionalData());
                    $open->external_redirect_link = $paymentInfo->getExternalRedirectLink();
                    $open->save();
                    return url("payment/fapshi/pay/?payment_id={$open->id}");
                }
                return $this->newPaymentLink($payer, $paymentInfo, $receiver);
            } finally {
                if ((int)($got->l ?? 0) === 1) {
                    \Illuminate\Support\Facades\DB::selectOne('SELECT RELEASE_LOCK(?) AS l', [$lock]);
                }
            }
        }

        return $this->newPaymentLink($payer, $paymentInfo, $receiver);
    }

    private function newPaymentLink(object $payer, object $paymentInfo, Object $receiver)
    {
        $payment = new PaymentRequest();
        $payment->payment_amount = $paymentInfo->getPaymentAmount();
        $payment->hook = $paymentInfo->getHook();
        $payment->payer_id = $paymentInfo->getPayerId();
        $payment->receiver_id = $paymentInfo->getReceiverId();
        $payment->currency_code = strtoupper($paymentInfo->getCurrencyCode());
        $payment->payment_method = $paymentInfo->getPaymentMethod();
        $payment->additional_data = json_encode($paymentInfo->getAdditionalData());
        $payment->payer_information = json_encode($payer->information());
        $payment->receiver_information = json_encode($receiver->information());
        $payment->external_redirect_link = $paymentInfo->getExternalRedirectLink();
        $payment->attribute = $paymentInfo->getAttribute();
        $payment->attribute_id = $paymentInfo->getAttributeId();
        $payment->payment_platform = $paymentInfo->getPaymentPlatForm();
        $payment->save();

        if ($payment->payment_method == 'ssl_commerz') {
            return url("payment/sslcommerz/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'stripe'){
            return url("payment/stripe/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'paymob_accept'){
            return url("payment/paymob/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'flutterwave'){
            return url("payment/flutterwave-v3/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'paytm'){
            return url("payment/paytm/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'paypal'){
            return url("payment/paypal/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'paytabs'){
            return url("payment/paytabs/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'liqpay'){
            return url("payment/liqpay/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'razor_pay'){
            return url("payment/razor-pay/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'senang_pay'){
            return url("payment/senang-pay/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'mercadopago'){
            return url("payment/mercadopago/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'bkash'){
            return url("payment/bkash/make-payment/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'paystack'){
            return url("payment/paystack/pay/?payment_id={$payment->id}");
        }else if($payment->payment_method == 'fapshi'){
            return url("payment/fapshi/pay/?payment_id={$payment->id}");
        }
        return false;
    }
}
