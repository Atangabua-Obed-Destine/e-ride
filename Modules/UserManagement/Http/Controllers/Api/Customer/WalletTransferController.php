<?php

namespace Modules\UserManagement\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Modules\UserManagement\Service\Interfaces\CustomerAccountServiceInterface;
use Modules\UserManagement\Service\Interfaces\CustomerServiceInterface;

class WalletTransferController extends Controller
{
    protected $customerService;
    protected $customerAccountService;

    public function __construct(CustomerServiceInterface $customerService, CustomerAccountServiceInterface $customerAccountService)
    {
        $this->customerService = $customerService;
        $this->customerAccountService = $customerAccountService;
    }

    public function transferERideToMartWallet(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'amount' => [
                'required',
                'numeric',
                'gt:0',
            ],
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $customer = Auth::user();
        if ($customer && $customer?->userAccount?->wallet_balance < $request->amount) {
            return response()->json(responseFormatter(constant: INSUFFICIENT_FUND_403), 403);
        }
        if (checkSelfExternalConfiguration()) {
            $martBaseUrl = externalConfig('mart_base_url')?->value;
            $systemSelfToken = externalConfig('system_self_token')?->value;
            $martToken = externalConfig('mart_token')?->value;
            try {
                $response = Http::post($martBaseUrl . '/api/v1/customer/wallet/transfer-mart-from-e-ride',
                    [
                        'bearer_token' => $request->bearerToken(),
                        'currency' => businessConfig('currency_code')?->value??"USD",
                        'amount' => $request->amount,
                        'token' => $martToken,
                        'external_base_url' => url('/'),
                        'external_token' => $systemSelfToken,
                    ]);
                if ($response->successful()) {
                    $martCustomerResponse = $response->json();
                    if ($martCustomerResponse['status']) {
                        $martCustomer = $martCustomerResponse['data'];
                        $customer = $this->customerService->findOneBy(criteria: ['phone' => $martCustomer['phone'], 'user_type' => CUSTOMER]);
                        if ($customer && $customer->userAccount) {
                            $this->customerService->walletTransfer(customer: $customer, data: [
                                'amount' => $request->amount,
                                'type' => 'debit'
                            ]);
                            $customer = $this->customerService->findOneBy(criteria: ['phone' => $martCustomer['phone'], 'user_type' => CUSTOMER]);
                            return response()->json(responseFormatter(constant: FUND_TRANSFER_200,content: $customer));
                        }
                    }
                    $martCustomer = $martCustomerResponse['errors'];
                    if ($martCustomer['error_code'] == 405) {
                        return response()->json(responseFormatter([
                            'response_code' => 'currency_not_match_403',
                            'message' => 'Currency not matched, Please contact support',
                        ]), 403);

                    }
                }else{
                    return response()->json(responseFormatter([
                        'response_code' => 'account_not_found_403',
                        'message' => 'mart account not found',
                    ]), 403);
                }
            }catch (\Exception $exception){

            }


        }
        return response()->json(responseFormatter([
            'response_code' => 'account_not_found_403',
            'message' => 'mart account not found',
        ]), 403);

    }

}
