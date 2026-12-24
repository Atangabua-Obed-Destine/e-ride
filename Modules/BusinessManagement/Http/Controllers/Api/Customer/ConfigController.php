<?php

namespace Modules\BusinessManagement\Http\Controllers\Api\Customer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use App\Lib\GoogleMaps;
use Illuminate\Support\Facades\Http;
use Modules\ZoneManagement\Lib\Cities;
use Illuminate\Support\Facades\Validator;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Modules\BusinessManagement\Http\Requests\UserLocationStore;
use Modules\BusinessManagement\Lib\AdditionalDataFieldNormalizer;
use Modules\BusinessManagement\Service\Interfaces\BusinessSettingServiceInterface;
use Modules\BusinessManagement\Service\Interfaces\CancellationReasonServiceInterface;
use Modules\BusinessManagement\Service\Interfaces\ParcelCancellationReasonServiceInterface;
use Modules\BusinessManagement\Service\Interfaces\ParcelRefundReasonServiceInterface;
use Modules\BusinessManagement\Service\Interfaces\SafetyAlertReasonServiceInterface;
use Modules\BusinessManagement\Service\Interfaces\SafetyPrecautionServiceInterface;
use Modules\BusinessManagement\Service\Interfaces\SettingServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;
use Modules\UserManagement\Lib\AdditionalDataForm;
use Modules\UserManagement\Service\Interfaces\UserLastLocationServiceInterface;
use Modules\ZoneManagement\Service\Interfaces\ZoneServiceInterface;

class ConfigController extends Controller
{
    protected $businessSettingService;
    protected $settingService;
    protected $cancellationReasonService;
    protected $parcelCancellationReasonService;
    protected $zoneService;
    protected $userLastLocationService;
    protected $tripRequestService;
    protected $parcelRefundReasonService;
    protected $safetyAlertReasonService;
    protected $safetyPrecautionService;

    public function __construct(BusinessSettingServiceInterface          $businessSettingService, SettingServiceInterface $settingService,
                                CancellationReasonServiceInterface       $cancellationReasonService, ZoneServiceInterface $zoneService,
                                UserLastLocationServiceInterface         $userLastLocationService, TripRequestServiceInterface $tripRequestService,
                                ParcelCancellationReasonServiceInterface $parcelCancellationReasonService, ParcelRefundReasonServiceInterface $parcelRefundReasonService,
                                SafetyAlertReasonServiceInterface        $safetyAlertReasonService, SafetyPrecautionServiceInterface $safetyPrecautionService)
    {
        $this->businessSettingService = $businessSettingService;
        $this->settingService = $settingService;
        $this->cancellationReasonService = $cancellationReasonService;
        $this->parcelCancellationReasonService = $parcelCancellationReasonService;
        $this->zoneService = $zoneService;
        $this->userLastLocationService = $userLastLocationService;
        $this->tripRequestService = $tripRequestService;
        $this->parcelRefundReasonService = $parcelRefundReasonService;
        $this->safetyAlertReasonService = $safetyAlertReasonService;
        $this->safetyPrecautionService = $safetyPrecautionService;
    }

    public function configuration()
    {
        $info = $this->businessSettingService->getAll(limit: 999, offset: 1);

        $loyaltyPoints = $info
            ->where('key_name', 'loyalty_points')
            ->firstWhere('settings_type', 'customer_settings')?->value;
        $martExternalSetting = false;
        if (checkSelfExternalConfiguration()) {
            $martBaseUrl = externalConfig('mart_base_url')?->value;
            $systemSelfToken = externalConfig('system_self_token')?->value;
            $martToken = externalConfig('mart_token')?->value;
            try {
                $response = Http::get($martBaseUrl . '/api/v1/configurations/get-external',
                    [
                        'mart_token' => $martToken,
                        'eride_base_url' => url('/'),
                        'eride_token' => $systemSelfToken,
                    ]);
                if ($response->successful()) {
                    $martResponse = $response->json();
                    $martExternalSetting = $martResponse['status'];
                }
            } catch (\Exception $exception) {

            }

        }
        $appVersions = $this->businessSettingService->getBy(criteria: ['settings_type' => APP_VERSION]);
        $dataValues = $this->settingService->getBy(criteria: ['settings_type' => SMS_CONFIG]);
        if ($dataValues->where('live_values.status', 1)->isEmpty()) {
            $smsConfiguration = 0;
        } else {
            $smsConfiguration = 1;
        }
        $zoneExtraFare = $this->zoneService->getBy(criteria: ['is_active' => 1, 'extra_fare_status' => 1]);
        $zoneExtraFare = $zoneExtraFare->map(function ($query) {
            return [
                'status' => $query->extra_fare_status,
                'zone_id' => $query->id,
                'reason' => $query->extra_fare_reason,
            ];
        });
        $customerLoginOptions = $info->firstWhere('key_name', 'customer_login_options')?->value ?? [];
        $socialMediaLogin = (bool)($customerLoginOptions['social_media_login'] ?? 0);
        $driverIdentityVerification = (bool)($info->firstWhere('key_name', 'driver_identity_verification')?->value ?? 0);
        $autoArrivalNotification = (bool)($info->firstWhere('key_name', 'auto_arrival_notification')?->value ?? 0);
        $configs = [
            'is_demo' => env('APP_MODE') != 'live',
            'maintenance_mode' => checkMaintenanceMode(),
            'required_pin_to_start_trip' => (bool)$info->firstWhere('key_name', 'required_pin_to_start_trip')?->value ?? false,
            'add_intermediate_points' => (bool)$info->firstWhere('key_name', 'add_intermediate_points')?->value ?? false,
            'business_name' => (string)$info->firstWhere('key_name', 'business_name')?->value ?? null,
            'logo' => $info->firstWhere('key_name', 'header_logo')->value ?? null,
            'bid_on_fare' => (bool)$info->firstWhere('key_name', 'bid_on_fare')?->value ?? 0,
            'country_code' => (string)$info->firstWhere('key_name', 'country_code')?->value ?? null,
            'business_address' => (string)$info->firstWhere('key_name', 'business_address')?->value ?? null,
            'business_contact_phone' => (string)$info->firstWhere('key_name', 'business_contact_phone')?->value ?? null,
            'business_contact_email' => (string)$info->firstWhere('key_name', 'business_contact_email')?->value ?? null,
            'business_support_phone' => (string)$info->firstWhere('key_name', 'business_support_phone')?->value ?? null,
            'business_support_email' => (string)$info->firstWhere('key_name', 'business_support_email')?->value ?? null,
            'conversion_status' => (bool)($loyaltyPoints['status'] ?? false),
            'conversion_rate' => (double)($loyaltyPoints['points'] ?? 0),
            'websocket_url' => $info->firstWhere('key_name', 'websocket_url')?->value ?? null,
            'websocket_port' => (string)($info->firstWhere('key_name', 'websocket_port')?->value ?: 6001),
            'websocket_key' => env('PUSHER_APP_KEY'),
            'websocket_scheme' => env('PUSHER_SCHEME'),
            'base_url' => url('/') . '/api/v1/',
            'review_status' => (bool)$info->firstWhere('key_name', CUSTOMER_REVIEW)?->value ?? null,
            'level_status' => (bool)$info->firstWhere('key_name', CUSTOMER_LEVEL)?->value ?? null,
            'search_radius' => $info->firstWhere('key_name', 'search_radius')?->value ?? 10000,
            'popular_tips' => $this->tripRequestService->getPopularTips()?->tips ?? 5,
            'driver_completion_radius' => $info->firstWhere('key_name', 'driver_completion_radius')?->value ?? 1000,
            'image_base_url' => [
                'profile_image_driver' => dynamicStorage('storage/app/public/driver/profile'),
                'profile_image_admin' => dynamicStorage('storage/app/public/employee/profile'),
                'banner' => dynamicStorage('storage/app/public/promotion/banner'),
                'vehicle_category' => dynamicStorage('storage/app/public/vehicle/category'),
                'vehicle_model' => dynamicStorage('storage/app/public/vehicle/model'),
                'vehicle_brand' => dynamicStorage('storage/app/public/vehicle/brand'),
                'profile_image' => dynamicStorage('storage/app/public/customer/profile'),
                // Private papers have no open address: the profile carries links that stop after two hours.
                'identity_image' => '',
                'documents' => '',
                'level' => dynamicStorage('storage/app/public/customer/level'),
                'pages' => dynamicStorage('storage/app/public/business/pages'),
                'conversation' => dynamicStorage('storage/app/public/conversation'),
                'parcel' => dynamicStorage('storage/app/public/parcel/category'),
                'parcel_pickup_proof' => dynamicStorage('storage/app/public/trip/parcel/proof/pickup'),
                'parcel_delivery_proof' => dynamicStorage('storage/app/public/trip/parcel/proof/delivery'),
                'payment_method' => dynamicStorage('storage/app/public/payment_modules/gateway_image'),
                'additional_data' => '',
            ],
            'currency_decimal_point' => $info->firstWhere('key_name', 'currency_decimal_point')?->value ?? null,
            'trip_request_active_time' => (int)$info->firstWhere('key_name', 'trip_request_active_time')?->value ?? 10,
            // Booking deposit, paid after a driver accepts (amounts are per trip).
            // Ways to pay (Trip management > Ways to pay): Mobile Money is always on.
            'payment_cash_status' => \Modules\TripManagement\Lib\PaymentWays::cash(),
            'payment_wallet_status' => \Modules\TripManagement\Lib\PaymentWays::wallet(),
            'booking_deposit_status' => \Modules\TripManagement\Lib\DepositSettings::enabled(),
            'booking_deposit_window_minutes' => \Modules\TripManagement\Lib\DepositSettings::all()['window_minutes'],
            'booking_deposit_free_cancel_seconds' => \Modules\TripManagement\Lib\DepositSettings::all()['free_cancel_seconds'],
            // Scheduled rides: 'booking' (paid when booked) or 'before_pickup' (asked before the pickup, once a driver accepted).
            'booking_deposit_scheduled_timing' => \Modules\TripManagement\Lib\DepositSettings::all()['scheduled_timing'],
            'booking_deposit_scheduled_free_cancel_minutes' => \Modules\TripManagement\Lib\DepositSettings::all()['scheduled_free_cancel_minutes'],
            // E-Ride Market: shops riders open, shared on WhatsApp (Modules/MarketManagement).
            'market_status' => class_exists(\Modules\MarketManagement\Lib\MarketSettings::class)
                && \Modules\MarketManagement\Lib\MarketSettings::enabled(),
            // E-Ride Jobs: verified jobs, one-tap apply (Modules/MarketManagement, JobSettings).
            'jobs_status' => class_exists(\Modules\MarketManagement\Lib\JobSettings::class)
                && \Modules\MarketManagement\Lib\JobSettings::enabled(),
            // E-Ride Move: trucks booked like rides, price agreed in person.
            'move_status' => \Modules\TripManagement\Lib\MoveSettings::enabled(),
            'move_deposit_status' => \Modules\TripManagement\Lib\DepositSettings::move()['status'],
            'move_deposit_window_minutes' => \Modules\TripManagement\Lib\DepositSettings::move()['window_minutes'],
            'move_deposit_free_cancel_seconds' => \Modules\TripManagement\Lib\DepositSettings::move()['free_cancel_seconds'],
            'move_directory_status' => \Modules\TripManagement\Lib\MoveSettings::all()['directory_status'],
            'currency_code' => $info->firstWhere('key_name', 'currency_code')?->value ?? null,
            'currency_symbol' => $info->firstWhere('key_name', 'currency_symbol')?->value ?? '$',
            'currency_symbol_position' => $info->firstWhere('key_name', 'currency_symbol_position')?->value ?? null,
            'about_us' => \Modules\BusinessManagement\Lib\PolicyPages::forApp($info->firstWhere('key_name', 'about_us')?->value),
            'privacy_policy' => \Modules\BusinessManagement\Lib\PolicyPages::forApp($info->firstWhere('key_name', 'privacy_policy')?->value),
            'refund_policy' => \Modules\BusinessManagement\Lib\PolicyPages::forApp($info->firstWhere('key_name', 'refund_policy')?->value),
            'terms_and_conditions' => \Modules\BusinessManagement\Lib\PolicyPages::forApp($info->firstWhere('key_name', 'terms_and_conditions')?->value),
            // The sign-up form asks to agree to the terms once they are published.
            'ask_terms' => \Modules\UserManagement\Lib\Consents::asked(),
            'legal' => \Modules\BusinessManagement\Lib\PolicyPages::forApp($info->firstWhere('key_name', 'legal')?->value),
            'verification' => (bool)$info->firstWhere('key_name', 'customer_verification')?->value ?? 0,
            'sms_verification' => (bool)$info->firstWhere('key_name', 'sms_verification')?->value ?? 0,
            'email_verification' => (bool)$info->firstWhere('key_name', 'email_verification')?->value ?? 0,
            'facebook_login' => $socialMediaLogin && (bool)($customerLoginOptions['social_login']['facebook'] ?? 0),
            'google_login' => $socialMediaLogin && (bool)($customerLoginOptions['social_login']['google'] ?? 0),
            'apple_login' => $socialMediaLogin && (bool)($customerLoginOptions['social_login']['apple'] ?? 0),
            'social_media_login' => $socialMediaLogin,
            'otp_resend_time' => (int)($info->firstWhere('key_name', 'otp_resend_time')?->value ?? 60),
            'vat_tax' => (double)get_cache('vat_percent') ?? 1,
            'payment_gateways' => collect($this->getPaymentMethods()),
            'referral_earning_status' => (bool)referralEarningSetting('referral_earning_status', CUSTOMER)?->value,
            'external_system' => $martExternalSetting,
            'mart_business_name' => $martExternalSetting ? externalConfig('mart_business_name')?->value ?? "6amMart" : "",
            'mart_app_url_android' => $martExternalSetting ? externalConfig('mart_app_url_android')?->value : "",
            'mart_app_minimum_version_android' => $martExternalSetting ? externalConfig('mart_app_minimum_version_android')?->value : null,
            'mart_app_url_ios' => $martExternalSetting ? externalConfig('mart_app_url_ios')?->value : "",
            'mart_app_minimum_version_ios' => $martExternalSetting ? externalConfig('mart_app_minimum_version_ios')?->value : null,
            'app_minimum_version_for_android' => (double)$appVersions->firstWhere('key_name', 'customer_app_version_control_for_android')?->value['minimum_app_version'] ?? 0,
            'app_url_for_android' => $appVersions->firstWhere('key_name', 'customer_app_version_control_for_android')?->value['app_url'] ?? null,
            'app_minimum_version_for_ios' => (double)$appVersions->firstWhere('key_name', 'customer_app_version_control_for_ios')?->value['minimum_app_version'] ?? 0,
            'app_url_for_ios' => $appVersions->firstWhere('key_name', 'customer_app_version_control_for_ios')?->value['app_url'] ?? null,
            'parcel_refund_status' => (bool)$info->firstWhere('key_name', 'parcel_refund_status')?->value ?? false,
            'parcel_refund_validity' => (int)$info->firstWhere('key_name', 'parcel_refund_validity')?->value ?? 0,
            'parcel_refund_validity_type' => $info->firstWhere('key_name', 'parcel_refund_validity_type')?->value ?? 'day',
            'firebase_otp_verification' => (bool)$info->firstWhere('key_name', 'firebase_otp_verification_status')?->value == 1,
            'sms_gateway' => (bool)$smsConfiguration,
            'zone_extra_fare' => $zoneExtraFare,
            'maximum_parcel_weight_status' => (bool)$info->firstWhere('key_name', 'max_parcel_weight_status')?->value == 1,
            'maximum_parcel_weight_capacity' => $info->firstWhere('key_name', 'max_parcel_weight_status')?->value == 1 ? (double)$info->firstWhere('key_name', 'max_parcel_weight')?->value : null,
            'parcel_weight_unit' => businessConfig(key: 'parcel_weight_unit', settingsType: PARCEL_SETTINGS)?->value ?? 'kg',
            'safety_feature_status' => (bool)$info->firstWhere('key_name', 'safety_feature_status')?->value == 1,
            'voice_message_status' => (bool)$info->firstWhere('key_name', 'chatting_setup_status')?->value == 1 && (bool)$info->firstWhere('key_name', 'voice_message_status')?->value == 1,
            'safety_feature_minimum_trip_delay_time' => $info->firstWhere('key_name', 'safety_feature_status')?->value == 1 ? convertTimeToSecond(
                $info->firstWhere('key_name', 'for_trip_delay')?->value['minimum_delay_time'],
                $info->firstWhere('key_name', 'for_trip_delay')?->value['time_format']
            ) : null,
            'safety_feature_minimum_trip_delay_time_type' => $info->firstWhere('key_name', 'safety_feature_status')?->value == 1 ? $info->firstWhere('key_name', 'for_trip_delay')?->value['time_format'] : null,
            'after_trip_completed_safety_feature_active_status' => (bool)$info->firstWhere('key_name', 'safety_feature_status')?->value == 1 && (bool)$info->firstWhere('key_name', 'after_trip_complete')?->value['safety_feature_active_status'] == 1,
            'after_trip_completed_safety_feature_set_time' => $info->firstWhere('key_name', 'after_trip_complete')?->value['safety_feature_active_status'] == 1 ? convertTimeToSecond(
                $info->firstWhere('key_name', 'after_trip_complete')?->value['set_time'],
                $info->firstWhere('key_name', 'after_trip_complete_time_format')?->value
            )
                : null,
            'after_trip_completed_safety_feature_set_time_type' => $info->firstWhere('key_name', 'after_trip_complete')?->value['safety_feature_active_status'] == 1 ? $info->firstWhere('key_name', 'after_trip_complete_time_format')?->value : null,

            'safety_feature_emergency_govt_number' => $info->firstWhere('key_name', 'emergency_number_for_call_status')?->value == 1 ? $info->firstWhere('key_name', 'emergency_govt_number_for_call')?->value : null,
            'otp_confirmation_for_trip' => (bool)$info->firstWhere('key_name', 'driver_otp_confirmation_for_trip')?->value == 1,
            'store_ordering_status' => \Modules\StoreManagement\Lib\StoreSettings::enabled(),
            'store_service_label' => \Modules\StoreManagement\Lib\StoreSettings::all()['service_label'],
            'stay_status' => \Modules\PlaceManagement\Lib\PlaceSettings::enabled(),
            'stay_label' => \Modules\PlaceManagement\Lib\PlaceSettings::all()['label'],
            'explore_status' => \Modules\PlaceManagement\Lib\PlaceSettings::enabled(),
            'explore_label' => \Modules\PlaceManagement\Lib\PlaceSettings::label(Cities::forRequest(request()), request()->header('X-Localization') === 'fr' ? 'fr' : 'en'),
            // Landmarks first in the place search; fixed "drop" prices on popular routes.
            'landmarks_status' => \Modules\PlaceManagement\Lib\LocalSettings::landmarks(),
            // Some landmarks come from OpenStreetMap: its contributors are credited under them.
            'map_credit' => (bool)\Illuminate\Support\Facades\Cache::remember('landmarks:osm', 3600, fn() => (int)\Modules\PlaceManagement\Entities\Landmark::where('source', 'osm')->exists()),
            'drop_fares_status' => \Modules\PlaceManagement\Lib\LocalSettings::dropFares(),
            // Health rides: the switch, the daily limit and the emergency numbers to show.
            'health_ride' => app(\Modules\TripManagement\Service\HealthRideService::class)->config(),
            // Lost and found: how long after a ride a rider can report, and the return fee.
            'lost_items' => [
                'status' => \Modules\TripManagement\Lib\LostItemSettings::enabled(),
                'report_days' => \Modules\TripManagement\Lib\LostItemSettings::all()['report_days'],
                'return_fee' => \Modules\TripManagement\Lib\LostItemSettings::all()['return_fee'],
            ],
            'schedule_trip_status' => (bool)$info->firstWhere('key_name', 'schedule_trip_status')?->value == 1,
            'minimum_schedule_book_time' => $info->firstWhere('key_name', 'schedule_trip_status')?->value ? convertTimeToSecond(
                (int)$info->firstWhere('key_name', 'minimum_schedule_book_time')?->value ?? 0,
                (string)$info->firstWhere('key_name', 'minimum_schedule_book_time_type')?->value ?? 'minute'
            ) : null,
            'minimum_schedule_book_time_type' => $info->firstWhere('key_name', 'minimum_schedule_book_time_type')?->value ?? 'minute',
            'advance_schedule_book_time' =>
                $info->firstWhere('key_name', 'schedule_trip_status')?->value ? convertTimeToSecond(
                    (int)$info->firstWhere('key_name', 'advance_schedule_book_time')?->value ?? 0,
                    (string)$info->firstWhere('key_name', 'advance_schedule_book_time_type')?->value ?? 'minute'
                ) : null,
            'advance_schedule_book_time_type' => $info->firstWhere('key_name', 'advance_schedule_book_time_type')?->value ?? 'minute',
            'wallet_add_fund_status' => (bool)$info->firstWhere('key_name', 'customer_wallet')?->value['add_fund_status'] ?? false,
            'wallet_minimum_deposit_limit' => $info->firstWhere('key_name', 'customer_wallet')?->value['min_deposit_limit'] ?? 1,
            'do_not_charge_customer_return_fee' => (bool)businessConfig('do_not_charge_customer_return_fee', PARCEL_SETTINGS)?->value ?? true,
            'post_max_size' => ini_get('post_max_size'),
            'upload_max_image_size' => maxUploadSize('image'),
            'upload_max_file_size' => maxUploadSize('file'),
            'is_otp_enabled' => isOtpEnabled(),
            'customer_login_options' => $info->firstWhere(key: 'key_name', operator: 'customer_login_options')?->value ?? ['manual_login' => 1, 'otp_login' => 0, 'social_media_login' => 0, 'social_login' => ['google' => 0, 'facebook' => 0, 'apple' => 0]],
            'is_real_time_location_sharing_enabled' => (bool) (businessConfig('enable_real_time_location_sharing', TRIP_SETTINGS)?->value ?? 0),
            'customer_additional_registration_form_fields' => AdditionalDataForm::fields(CUSTOMER),
            'female_only_ride_service' => (bool) (businessConfig('female_only_ride_service', TRIP_SETTINGS)?->value ?? 0),
            'driver_identity_verification' => $driverIdentityVerification,
            'driver_identity_verification_message' => $driverIdentityVerification ? translate($info->firstWhere('key_name', 'driver_identity_verification_message')?->value) : null,
            'auto_arrival_notification' => $autoArrivalNotification,
            'auto_arrival_notification_time' => $autoArrivalNotification ? (int)convertTimeToSecond($info->firstWhere('key_name', 'auto_arrival_notification_time')?->value, 'minute') : null,
            'auto_arrival_notification_message' => $autoArrivalNotification ? translate(key: $info->firstWhere('key_name', 'auto_arrival_notification_customer_message')?->value, replace: ['min' => convertTimeToSecond($info->firstWhere('key_name', 'auto_arrival_notification_time')?->value, 'minute')]) : null,
        ];

        return response()->json($configs);
    }

    public function getPaymentMethods()
    {
        $methods = $this->settingService->getBy(criteria: ['settings_type' => PAYMENT_CONFIG]);
        $data = [];
        foreach ($methods as $method) {
            $additionalData = json_decode($method->additional_data, true);
            if ($method?->is_active == 1) {
                // The Mobile Money fee: what Fapshi charges, added on top and paid by the
                // customer (FapshiClient::surchargeFor), so the app can show it before paying.
                $fapshi = $method->key_name === 'fapshi' ? new \Modules\Gateways\Services\FapshiClient() : null;
                $data[] = [
                    'gateway' => $method->key_name,
                    'gateway_title' => $additionalData['gateway_title'],
                    'gateway_image' => $additionalData['gateway_image'],
                    'fee_percent' => $fapshi ? $fapshi->feePercent() : 0,
                    'fee_fixed' => $fapshi ? $fapshi->feeFixed() : 0,
                ];
            }
        }
        return collect($data);
    }

    public function pages($page_name)
    {
        $validated = in_array($page_name, ['about_us', 'privacy_and_policy', 'terms_and_conditions', 'legal']);

        if (!$validated) {
            return response()->json(responseFormatter(DEFAULT_400), 400);
        }

        $data = businessConfig(key: $page_name, settingsType: PAGES_SETTINGS);
        return response(responseFormatter(DEFAULT_200, [$data]));

    }

    public function placeApiAutocomplete(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'search_text' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, null, null, null, errorProcessor($validator)), 400);
        }

        $mapApiKey = businessConfig(GOOGLE_MAP_API)?->value['map_api_key_server'] ?? null;
        $url = 'https://places.googleapis.com/v1/places:autocomplete';
        $data = [
            'input' => $request->input('search_text'),
            // Places in Cameroon only, named in the app's language.
            'includedRegionCodes' => ['cm'],
            'languageCode' => $request->header('X-Localization') === 'fr' ? 'fr' : 'en',
        ];
        // One search = one Google session (the letters typed, then the place chosen), which
        // Google bills as one: the app sends the same token with each letter and with the details.
        if (self::sessionToken($request)) {
            $data['sessionToken'] = self::sessionToken($request);
        }

        // API Headers
        $headers = [
            'Content-Type' => 'application/json',
            'X-Goog-Api-Key' => $mapApiKey,
            'X-Goog-FieldMask' => '*'
        ];

        // Nearby places first: the app sends where the user is. A bias, not a
        // restriction, so places further away can still be found.
        if (is_numeric($request->input('lat')) && is_numeric($request->input('lng'))) {
            $data['locationBias'] = [
                'circle' => [
                    'center' => ['latitude' => (float)$request->input('lat'), 'longitude' => (float)$request->input('lng')],
                    'radius' => 50000.0,
                ],
            ];
        }

        // Send POST request
        $response = GoogleMaps::ask('search', fn($http) => $http->withHeaders($headers)->post($url, $data));
        $result = $response?->successful() ? ($response->json() ?? []) : [];
        // The rider's saved places and E-Ride's landmarks come first, in Google's own shape:
        // those of the city the rider is in, or of the city they typed.
        $ours = app(\Modules\PlaceManagement\Service\LandmarkService::class)->suggestions((string)$request->input('search_text'), auth('api')->id(),
            Cities::forRequest($request), $request->input('lat'), $request->input('lng'), always: empty($result['suggestions']));
        if ($ours) {
            $result['suggestions'] = array_merge($ours, $result['suggestions'] ?? []);
        }
        // Nothing found is an empty list, not an empty answer: the apps kept the last list on screen.
        $result['suggestions'] ??= [];
        return response()->json(responseFormatter(DEFAULT_200, $result), 200);
    }

    /** The app's Google session token for one search (letters it may hold: letters, digits, - and _). */
    private static function sessionToken(Request $request): ?string
    {
        $t = (string)$request->input('session_token', '');
        return preg_match('/^[A-Za-z0-9_-]{8,64}$/', $t) ? $t : null;
    }

    public function placeApiDetails(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'placeid' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, null, null, null, errorProcessor($validator)), 400);
        }
        // A landmark or a saved place: answered here, without Google.
        $landmarks = app(\Modules\PlaceManagement\Service\LandmarkService::class);
        if ($landmarks->isOurs((string)$request['placeid'])) {
            $place = $landmarks->details((string)$request['placeid']);
            return $place
                ? response()->json(responseFormatter(DEFAULT_200, $place), 200)
                : response()->json(responseFormatter(DEFAULT_404), 404);
        }
        $mapApiKey = businessConfig(GOOGLE_MAP_API)?->value['map_api_key_server'] ?? null;
        // Only what the apps use (where the place is, its name and address): Google bills
        // details by the fields asked for, and '*' is the dearest kind.
        $headers = [
            'Content-Type' => 'application/json',
            'X-Goog-Api-Key' => $mapApiKey,
            'X-Goog-FieldMask' => 'id,location,formattedAddress,shortFormattedAddress'
        ];
        $query = ['languageCode' => $request->header('X-Localization') === 'fr' ? 'fr' : 'en'];
        if (self::sessionToken($request)) {
            $query['sessionToken'] = self::sessionToken($request);
        }
        $response = GoogleMaps::ask('search', fn($http) => $http->withHeaders($headers)->get('https://places.googleapis.com/v1/places/' . rawurlencode((string)$request['placeid']), $query));
        if (!$response || !is_numeric($response->json('location.latitude'))) {
            return response()->json(responseFormatter(constant: ['response_code' => 'place_not_found_404',
                'message' => translate('We could not find this place right now. Choose another one, or set it on the map.')]), 404);
        }

        return response()->json(responseFormatter(DEFAULT_200, $response->json()), 200);
    }


    public function distanceApi(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'origin_lat' => 'required',
            'origin_lng' => 'required',
            'destination_lat' => 'required',
            'destination_lng' => 'required',
            'mode' => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, null, null, null, errorProcessor($validator)), 400);
        }

        $mapApiKey = businessConfig(GOOGLE_MAP_API)?->value['map_api_key_server'] ?? null;
        $result = GoogleMaps::ask('routes', fn($http) => $http->get(MAP_API_BASE_URI . '/distancematrix/json?origins=' . $request['origin_lat'] . ',' . $request['origin_lng'] . '&destinations=' . $request['destination_lat'] . ',' . $request['destination_lng'] . '&travelmode=' . $request['mode'] . '&key=' . $mapApiKey))?->json();
        if (!$result && ($guess = estimatedRoute([$request['origin_lat'], $request['origin_lng']], [$request['destination_lat'], $request['destination_lng']]))) {
            // In Google's shape, from E-Ride's own estimate.
            $result = ['status' => 'OK', 'estimated' => true, 'rows' => [['elements' => [['status' => 'OK',
                'distance' => ['value' => $guess['distance_m'], 'text' => number_format($guess['distance_m'] / 1000, 1) . ' km'],
                'duration' => ['value' => $guess['duration_sec'], 'text' => max(1, (int)round($guess['duration_sec'] / 60)) . ' mins']]]]]];
        }

        return response()->json(responseFormatter(DEFAULT_200, $result), 200);
    }

    #
    public function getRoutes(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required'
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $trip = $this->tripRequestService->findOne(id: $request->trip_request_id, relations: ['coordinate', 'vehicleCategory']);
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404, errors: errorProcessor($validator)), 403);
        }

        $pickupCoordinates = [
            $trip->driver?->lastLocations->latitude,
            $trip->driver?->lastLocations->longitude,
        ];

        $intermediateCoordinates = [];
        if ($trip->current_status == ONGOING) {
            $destinationCoordinates = [
                $trip->coordinate->destination_coordinates->latitude,
                $trip->coordinate->destination_coordinates->longitude,
            ];
            $intermediateCoordinates = $trip->coordinate->intermediate_coordinates ? json_decode($trip->coordinate->intermediate_coordinates, true) : [];
        } else {
            $destinationCoordinates = [
                $trip->coordinate->pickup_coordinates->latitude,
                $trip->coordinate->pickup_coordinates->longitude,
            ];
        }

        $drivingMode = resolveDrivingMode($trip->vehicleCategory?->type);

        // Asked every few seconds by both apps: the stored route, cut at the driver.
        $getRoutes = liveTripRoutes(
            tripId: (string)$trip->id,
            leg: $trip->current_status == ONGOING ? 'trip' : 'pickup',
            origin: $pickupCoordinates,
            destination: $destinationCoordinates,
            intermediate: $intermediateCoordinates,
            drivingMode: $drivingMode,
        );

        // No road route from Google (an error array, not a list): a clean "not
        // found" instead of a server error. Not an empty list: app versions
        // already installed read the first route of any 200 answer.
        if (!is_array($getRoutes) || isset($getRoutes['error'])) {
            return response()->json(responseFormatter(DEFAULT_404), 404);
        }
        foreach ($getRoutes as $route) {
            if (is_array($route) && ($route['drive_mode'] ?? null) == $drivingMode[0]) {
                return [$this->tripRequestService->resolveRouteProgress($trip, $route)];
            }
        }
        return response()->json(responseFormatter(DEFAULT_404), 404);
    }

    #
    public function geocodeApi(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'lat' => 'required',
            'lng' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, null, null, null, errorProcessor($validator)), 400);
        }
        $mapApiKey = businessConfig(GOOGLE_MAP_API)?->value['map_api_key_server'] ?? null;
//        $response = Http::get(MAP_API_BASE_URI . '/geocode/json?latlng=' . $request->lat . ',' . $request->lng . '&key=' . $mapApiKey . '&components=country:IN');

        $result = GoogleMaps::ask('geocode', fn($http) => $http->get(MAP_API_BASE_URI . '/geocode/json?latlng=' . $request->lat . ',' . $request->lng . '&key=' . $mapApiKey))?->json();
        // Google refused, is unreachable or found nothing: the nearest landmark instead.
        if (!is_array($result) || ($result['status'] ?? null) !== 'OK' || empty($result['results'])) {
            $result = app(\Modules\PlaceManagement\Service\LandmarkService::class)
                ->addressNear((float)$request->lat, (float)$request->lng, $request->header('X-Localization') === 'fr' ? 'fr' : 'en');
        }
        return response()->json(responseFormatter(DEFAULT_200, $result), 200);
    }

    #
    public function userLastLocation(UserLocationStore $request)
    {
        return \Modules\UserManagement\Service\LastPosition::keep(auth('api')->user(), $request->latitude, $request->longitude);
    }

    #
    public function getZone(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'lat' => 'required',
            'lng' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, null, null, null, errorProcessor($validator)), 400);
        }

        $point = new Point($request->lat, $request->lng);
        $area = \Modules\ZoneManagement\Lib\RideArea::at($request->lat, $request->lng, auth('api')->user());
        $zone = $area ? $this->zoneService->findOne($area['id']) : null;
        if ($zone) {
            return response()->json(responseFormatter(DEFAULT_200, $zone), 200);
        }

        return response()->json(responseFormatter(ZONE_RESOURCE_404), 403);
    }

    #
    public function cancellationReasonList()
    {
        $ongoingRide = $this->cancellationReasonService->getBy(criteria: ['cancellation_type' => 'ongoing_ride', 'user_type' => 'customer', 'is_active' => 1], orderBy: ['created_at' => 'asc'])->map(fn($r) => translate($r->title))->values()->all();
        $acceptedRide = $this->cancellationReasonService->getBy(criteria: ['cancellation_type' => 'accepted_ride', 'user_type' => 'customer', 'is_active' => 1], orderBy: ['created_at' => 'asc'])->map(fn($r) => translate($r->title))->values()->all();
        $data = [
            'ongoing_ride' => $ongoingRide,
            'accepted_ride' => $acceptedRide,
        ];
        return response(responseFormatter(DEFAULT_200, $data));
    }

    public function parcelCancellationReasonList()
    {
        $ongoingRide = $this->parcelCancellationReasonService->getBy(criteria: ['cancellation_type' => 'ongoing_ride', 'user_type' => 'customer', 'is_active' => 1], orderBy: ['created_at' => 'asc'])->map(fn($r) => translate($r->title))->values()->all();
        $acceptedRide = $this->parcelCancellationReasonService->getBy(criteria: ['cancellation_type' => 'accepted_ride', 'user_type' => 'customer', 'is_active' => 1], orderBy: ['created_at' => 'asc'])->map(fn($r) => translate($r->title))->values()->all();
        $data = [
            'ongoing_ride' => $ongoingRide,
            'accepted_ride' => $acceptedRide,
        ];
        return response(responseFormatter(DEFAULT_200, $data));
    }

    public function parcelRefundReasonList()
    {
        $parcelRefundReasonList = $this->parcelRefundReasonService->getBy(criteria: ['is_active' => 1])->pluck('title')->toArray();
        return response(responseFormatter(DEFAULT_200, $parcelRefundReasonList));
    }

    public function otherEmergencyContactList(): JsonResponse
    {
        $criteria = [
            'settings_type' => SAFETY_FEATURE_SETTINGS,
            'key_name' => 'emergency_other_numbers_for_call'
        ];
        $emergencyOtherNumberList = businessConfig(key: 'emergency_number_for_call_status', settingsType: 'safety_feature_settings')?->value == 1 ? $this->businessSettingService->findOneBy(criteria: $criteria)?->value : null;
        return response()->json(responseFormatter(constant: DEFAULT_200, content: $emergencyOtherNumberList));
    }

    public function safetyAlertReasonList(): JsonResponse
    {
        $criteria = [
            'is_active' => 1,
            'reason_for_whom' => CUSTOMER
        ];
        $safetyAlertReasons = businessConfig(key: 'safety_alert_reasons_status', settingsType: 'safety_feature_settings')?->value == 1
            ? $this->safetyAlertReasonService->getBy(criteria: $criteria)->pluck('reason')->map(function ($reason) {
                return ['reason' => $reason];
            })
            : null;
        return response()->json(responseFormatter(constant: DEFAULT_200, content: $safetyAlertReasons));
    }

    public function safetyPrecautionList(): JsonResponse
    {
        $criteria = [
            'is_active' => 1,
            ['for_whom', 'like', '%' . CUSTOMER . '%'],
        ];
        $safetyPrecautions = $this->safetyPrecautionService->getBy(criteria: $criteria);
        $responseData = $safetyPrecautions->map(function ($item) {
            return [
                'title' => $item['title'],
                'description' => $item['description'],
            ];
        });
        return response()->json(responseFormatter(constant: DEFAULT_200, content: $responseData));
    }

    public function calculateDistance(Request $request)
    {
        $trip = $this->tripRequestService->findOneBy(criteria: [
            'id' => $request->trip_request_id,
        ]);
        $destinationCoordinates = json_decode($trip?->coordinate, true);

        $data = [];
        $data['from_longitude'] = (float)$request->driver_last_longitude;
        $data['from_latitude'] = (float)$request->driver_last_latitude;
        $data['to_longitude'] = (float)$destinationCoordinates['destination_coordinates']['coordinates'][0];
        $data['to_latitude'] = (float)$destinationCoordinates['destination_coordinates']['coordinates'][1];
        $distanceToReach = number_format(distanceCalculator($data) * 1.3, 2);

        return response()->json(['distance' => $distanceToReach], 200);
    }


}
