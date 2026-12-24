<?php

namespace Modules\TripManagement\Http\Controllers\Api\Driver;

use App\Exceptions\ImageUploadException;
use App\Events\AnotherDriverTripAcceptedEvent;
use App\Events\DriverTripAcceptedEvent;
use App\Events\DriverTripCancelledEvent;
use App\Events\DriverTripCompletedEvent;
use App\Events\DriverTripStartedEvent;
use App\Jobs\SendPushNotificationJob;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Gateways\Traits\Payment;
use Modules\Gateways\Traits\SmsGatewayForMessage;
use Modules\TransactionManagement\Traits\TransactionTrait;
use Modules\TripManagement\Lib\CommonTrait;
use Modules\TripManagement\Lib\CouponCalculationTrait;
use Modules\TripManagement\Service\Interfaces\FareBiddingServiceInterface;
use Modules\TripManagement\Service\Interfaces\RejectedDriverRequestServiceInterface;
use Modules\TripManagement\Service\Interfaces\TempTripNotificationServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestCoordinateServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestTimeServiceInterface;
use Modules\TripManagement\Service\TripDepositService;
use Modules\TripManagement\Transformers\TripRequestResource;
use Modules\UserManagement\Lib\LevelHistoryManagerTrait;
use Modules\UserManagement\Service\Interfaces\DriverAvailabilityScheduleServiceInterface;
use Modules\UserManagement\Service\Interfaces\DriverDetailServiceInterface;
use Modules\UserManagement\Service\Interfaces\UserLastLocationServiceInterface;
use Modules\UserManagement\Service\Interfaces\UserServiceInterface;

class TripRequestController extends Controller
{

    use CommonTrait, TransactionTrait, Payment, CouponCalculationTrait, LevelHistoryManagerTrait, SmsGatewayForMessage;

    protected $tripRequestService;
    protected $tripRequestTimeService;
    protected $tripRequestCoordinateService;
    protected $userLastLocationService;
    protected $userService;
    protected $driverDetailService;
    protected $tempTripNotificationService;
    protected $fareBiddingService;
    protected $rejectedDriverRequestService;
    protected $driverAvailabilityScheduleService;

    public function __construct(
        TripRequestServiceInterface                $tripRequestService,
        TripRequestTimeServiceInterface            $tripRequestTimeService,
        TripRequestCoordinateServiceInterface      $tripRequestCoordinateService,
        UserLastLocationServiceInterface           $userLastLocationService,
        UserServiceInterface                       $userService,
        DriverDetailServiceInterface               $driverDetailService,
        TempTripNotificationServiceInterface       $tempTripNotificationService,
        FareBiddingServiceInterface                $fareBiddingService,
        RejectedDriverRequestServiceInterface      $rejectedDriverRequestService,
        DriverAvailabilityScheduleServiceInterface $driverAvailabilityScheduleService,
    )
    {
        $this->tripRequestService = $tripRequestService;
        $this->tripRequestTimeService = $tripRequestTimeService;
        $this->tripRequestCoordinateService = $tripRequestCoordinateService;
        $this->userLastLocationService = $userLastLocationService;
        $this->userService = $userService;
        $this->driverDetailService = $driverDetailService;
        $this->tempTripNotificationService = $tempTripNotificationService;
        $this->fareBiddingService = $fareBiddingService;
        $this->rejectedDriverRequestService = $rejectedDriverRequestService;
        $this->driverAvailabilityScheduleService = $driverAvailabilityScheduleService;
    }

    public function showRideDetails(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $relations = ['tripStatus', 'customer', 'driver', 'time', 'coordinate', 'time', 'fee', 'parcelRefund'];
        $criteria = ['type' => 'ride_request', 'driver_id' => auth('api')->id(), 'id' => $request->trip_request_id];
        $orderBy = ['created_at' => 'desc'];
        $withAvgRelations = [['customerReceivedReviews', 'rating']];
        $trip = $this->tripRequestService->findOneBy(criteria: $criteria, withAvgRelations: $withAvgRelations, relations: $relations, orderBy: $orderBy);

        if (!$trip || $trip->fee->cancelled_by == 'driver' || (!$trip->driver_id && $trip->current_status == 'cancelled') || ($trip->driver_id && $trip->payment_status == PAID)) {
            return response()->json(responseFormatter(constant: DEFAULT_404), 404);
        }
        $trip = TripRequestResource::make($trip);
        return response()->json(responseFormatter(constant: DEFAULT_200, content: $trip));
    }

    public function allRideList()
    {
        $trips = $this->tripRequestService->allRideList();
        if (!$trips) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404, content: $trips));
        }
        $data = TripRequestResource::collection($trips);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $data));
    }

    public function rideWaiting(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'waiting_status' => 'required|in:pause,resume'
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $time = $this->tripRequestTimeService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id]);
        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request->trip_request_id], relations: ['customer']);
        if (!$time || !$trip) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        // Only the trip's own driver, and only while the trip is running.
        if ($trip->driver_id != auth('api')->id() || $trip->current_status != ONGOING) {
            return response()->json(responseFormatter(DEFAULT_400), 403);
        }
        // Explicit pause / resume: repeating the current state is a no-op.
        if (!$this->tripRequestService->setRidePaused($trip, $time, $request->waiting_status == 'pause')) {
            return response()->json(responseFormatter(DEFAULT_UPDATE_200));
        }
        $rideRequestType = $trip->ride_request_type == SCHEDULED ? 'schedule_ride_' : 'trip_';
        $waitingStatus = $request->waiting_status == 'resume' ? 'resumed' : 'paused';
        $push = getNotification($rideRequestType . $waitingStatus);
        sendDeviceNotification(
            fcm_token: $trip->customer->fcm_token,
            title: translate(key: $push['title'], locale: $trip?->customer?->current_language_key),
            description: textVariableDataFormat(value: $push['description'], tripId: $trip?->ref_id, locale: $trip?->customer?->current_language_key),
            status: $push['status'],
            ride_request_id: $trip->id,
            type: $trip->type,
            notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
            action: $push['action'],
            user_id: $trip->customer->id
        );

        return response()->json(responseFormatter(DEFAULT_UPDATE_200));
    }

    public function rideList(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'filter' => Rule::in([TODAY, PREVIOUS_DAY, THIS_WEEK, LAST_WEEK, LAST_7_DAYS, THIS_MONTH, LAST_MONTH, THIS_YEAR, ALL_TIME, CUSTOM_DATE]),
            'status' => Rule::in([ALL, PENDING, ONGOING, COMPLETED, CANCELLED, RETURNED, ACCEPTED, SCHEDULED]),
            'start' => 'required_if:filter,custom_date|required_with:end|date',
            'end' => 'required_if:filter,custom_date|required_with:start|date',
            'limit' => 'required|numeric|min:1',
            'offset' => 'required|numeric|min:0'
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $data = $this->tripRequestService->rideList(data: $validator->validated());
        $resource = TripRequestResource::setData('distance_wise_fare')::collection($data);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $resource, limit: $request['limit'], offset: $request['offset']));
    }

    public function arrivalTime(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required'
        ]);

        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $time = $this->tripRequestTimeService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id]);
        if (!$time) {
            return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
        }
        $this->tripRequestTimeService->updatedBy(criteria: ['trip_request_id' => $request->trip_request_id], data: ['driver_arrives_at' => now()]);

        return response()->json(responseFormatter(constant: DEFAULT_UPDATE_200));
    }

    public function lastRideDetails()
    {
        $relations = ['fee', 'parcelRefund'];
        $lastRide = $this->tripRequestService->findOneBy(criteria: ['driver_id' => auth('api')->id(), 'type' => RIDE_REQUEST], relations: $relations, orderBy: ['created_at' => 'desc']);
        if (!$lastRide) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404, content: $lastRide));
        }
        $data = [];
        $data[] = TripRequestResource::make($lastRide->append('distance_wise_fare'));

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $data));
    }

    public function coordinateArrival(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'is_reached' => 'required|in:coordinate_1,coordinate_2,destination',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $tripCoordinate = $this->tripRequestCoordinateService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id]);
        $data = match ($request->is_reached) {
            'coordinate_1' => ['is_reached_1' => true],
            'coordinate_2' => ['is_reached_2' => true],
            'destination' => ['is_reached_destination' => true],
        };
        $this->tripRequestCoordinateService->update(id: $tripCoordinate->id, data: $data);

        return response()->json(responseFormatter(DEFAULT_UPDATE_200));
    }

    public function pendingParcelList(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric',
            'offset' => 'required|numeric',
        ]);

        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $data = $this->tripRequestService->getPendingParcel(data: array_merge($validator->validated(), ['user_column' => 'driver_id']));

        $trips = TripRequestResource::collection($data);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $trips, limit: $request->limit, offset: $request->offset));
    }

    public function unpaidParcelRequest(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric',
            'offset' => 'required|numeric',
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $relations = ['customer', 'driver', 'vehicleCategory', 'vehicleCategory.tripFares', 'vehicle', 'coupon', 'time',
            'coordinate', 'fee', 'tripStatus', 'zone', 'vehicle.model', 'fare_biddings', 'parcel', 'parcelUserInfo'];
        $criteria = [
            'driver_id' => auth('api')->id(),
            'type' => PARCEL,
            'payment_status' => UNPAID,
            ['driver_id', '!=', NULL]
        ];
        $whereHasRelations = [
            'parcel' => ['payer' => SENDER]
        ];
        $data = $this->tripRequestService->getBy(criteria: $criteria, whereHasRelations: $whereHasRelations, relations: $relations, limit: $request->limit, offset: $request->offset);
        $trips = TripRequestResource::collection($data);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $trips, limit: $request->limit, offset: $request->offset));
    }

    public function resendOtp(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
        ]);

        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request->trip_request_id], relations: ['customer']);
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 404);
        }

        // A food order goes back to the store, which gives the rider the code: it
        // gets it again by SMS (and sees it on its order board), not the customer.
        $storeOrder = \Modules\StoreManagement\Entities\StoreOrder::where('trip_request_id', $trip->id)->first();
        if ($storeOrder) {
            $trip->otp && app(\Modules\StoreManagement\Service\Interfaces\StoreOrderServiceInterface::class)->tellStoreReturnCode($storeOrder, (string)$trip->otp);
            return response()->json(responseFormatter(DEFAULT_UPDATE_200, TripRequestResource::make($trip)));
        }
        $push = getNotification('parcel_returning_otp');
        sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
            title: translate(key: $push['title'], locale: $trip?->customer?->current_language_key),
            description: textVariableDataFormat(value: $push['description'], otp: $trip->otp, parcelId: $trip->ref_id, locale: $trip?->customer?->current_language_key),
            status: $push['status'],
            ride_request_id: $request->trip_request_id,
            type: $trip->type,
            notification_type: 'parcel',
            action: $push['action'],
            user_id: $trip->customer->id
        );

        return response()->json(responseFormatter(DEFAULT_UPDATE_200, TripRequestResource::make($trip)));
    }

    public function matchOtp(Request $request): JsonResponse
    {
        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request->trip_request_id], relations: ['customer', 'coordinate']);
        $requirePickupProof = $trip && $trip->is_parcel_delivery_proof_enabled && $trip->type == PARCEL;

        $rules = [
            'trip_request_id' => 'required',
            'otp' => [
                Rule::requiredIf(function () {
                    return (bool) businessConfig(
                            key: 'driver_otp_confirmation_for_trip',
                            settingsType: TRIP_SETTINGS
                        )?->value == 1;
                }),
                'nullable',
                'digits:4',
            ],
        ];
        if ($requirePickupProof) {
            $rules['pickup_proof_images'] = 'required|array|min:1';
            $rules['pickup_proof_images.*'] = 'image|mimes:' . str_replace(['.', ' '], '', IMAGE_ACCEPTED_EXTENSIONS) . '|max:' . convertBytesToKiloBytes(maxUploadSize('image'));
        }
        $validator = Validator::make(
            $request->all(),
            $rules,
            [
                'trip_request_id.required' => 'trip_id_is_required',
                'otp.required' => 'otp_is_required',
                'otp.digits' => 'otp_must_be_4_digits',

                'pickup_proof_images.required' => 'pickup_proof_images_are_required',
                'pickup_proof_images.array' => 'pickup_proof_images_must_be_an_array',
                'pickup_proof_images.min' => 'at_least_one_pickup_proof_image_is_required',

                'pickup_proof_images.*.image' => 'pickup_proof_image_must_be_an_image',
                'pickup_proof_images.*.mimes' => 'pickup_proof_image_has_invalid_format',
                'pickup_proof_images.*.max' => 'pickup_proof_image_size_exceeds_the_maximum_limit',
            ]
        );
        if ($validator->fails()) {

            $errors = [];

            foreach ($validator->errors()->messages() as $field => $messages) {

                foreach ($messages as $message) {

                    $errorCode = match ($message) {
                        'trip_id_is_required' => 'trip_request_id',
                        'otp_is_required' => 'otp',
                        'otp_must_be_4_digits' => 'invalid_otp',

                        'pickup_proof_images_are_required',
                        'pickup_proof_images_must_be_an_array',
                        'at_least_one_pickup_proof_image_is_required' => 'pickup_proof_images',

                        'pickup_proof_image_must_be_an_image' => 'invalid_pickup_proof_image',
                        'pickup_proof_image_has_invalid_format' => 'invalid_pickup_proof_image_format',
                        'pickup_proof_image_size_exceeds_the_maximum_limit' => 'pickup_proof_image_size_exceeds',

                        default => 'validation_error',
                    };

                    $errors[] = [
                        'error_code' => translate($errorCode),
                        'message' => translate($message),
                    ];
                }
            }

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: $errors), 403);
        }

        if (!$trip) {
            return response()->json(responseFormatter(TRIP_REQUEST_404, errors: [['error_code' => translate('invalid_trip'), 'message' => translate('trip_not_found')]]), 403);
        }
        if ($trip->driver_id != auth('api')->id()) {
            return response()->json(responseFormatter(DEFAULT_404, errors: [['error_code' => translate('invalid_user'), 'message' => translate('user_not_found')]]), 403);
        }
        if (array_key_exists('otp', $request->all()) && $request['otp'] && $trip->otp !== $request['otp']) {

            return response()->json(responseFormatter(OTP_MISMATCH_404, errors: [['error_code' => translate('invalid_otp'), 'message' => translate('OTP_did_not_match')]]), 403);
        }
        if (app(TripDepositService::class)->blocksStart($trip)) {
            return $this->depositPendingResponse();
        }
        if ($notAtPickup = $this->notAtPickupResponse($trip)) {
            return $notAtPickup;
        }

        $driverOngoingTrip = $this->tripRequestService->findOneBy(criteria: ['driver_id' => auth('api')->id(), 'type' => RIDE_REQUEST, 'current_status' => ONGOING]);
        if ($driverOngoingTrip) {
            return response()->json(responseFormatter(constant: TRIP_STATUS_ONGOING_403, errors: [['error_code' => translate('trip_already_ongoing'), 'message' => translate('You cannot start this trip because a previous trip has not been completed.') . ' ' . translate('Please complete the ongoing trip before starting a new one.')]]), 403);
        }

        $data = [
            'current_status' => ONGOING
        ];
        $uploadedPickupImages = [];
        if ($requirePickupProof) {
            foreach ((array)$request->file('pickup_proof_images') as $image) {
                try {
                    $fileName = fileUploader('trip/parcel/proof/pickup/', $image->getClientOriginalExtension(), $image);
                } catch (ImageUploadException) {
                    continue;
                }
                if ($fileName) {
                    $uploadedPickupImages[] = $fileName;
                }
            }

            if (empty($uploadedPickupImages)) {
                return response()->json(responseFormatter(constant: DEFAULT_400,
                    errors: [
                        ['error_code' => 'pickup_proof_images',
                            'message' => translate( Str::plural('image', count((array)$request->file('pickup_proof_images'))) . ' corrupted')
                        ]]), 403);
            }
        }

        try {
            DB::beginTransaction();
            $this->tripRequestService->updatedBy(criteria: ['id' => $request->trip_request_id], data: $data);
            $trip->tripStatus()->update(['ongoing' => now()]);

            if ((businessConfig('enable_real_time_location_sharing', TRIP_SETTINGS)?->value ?? 0) && $trip->type == RIDE_REQUEST) {
                $trip->tripNavigation()->firstOrCreate(
                    [],
                    ['encoded_polyline' => $trip->encoded_polyline]
                );
            }

            if ($requirePickupProof) {
                $trip->proofImage()->updateOrCreate([], ['pickup_proof_images' => $uploadedPickupImages]);
            }
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            foreach ($uploadedPickupImages as $fileName) {
                fileRemover('trip/parcel/proof/pickup/', $fileName);
            }
            return response()->json(responseFormatter(constant: DEFAULT_400), 403);
        }

        if ($trip->customer->fcm_token && !$this->isStoreOrderTrip($trip)) {
            $push = $trip->ride_request_type == SCHEDULED ? getNotification('schedule_ride_started') : getNotification('trip_started');
            sendDeviceNotification(
                fcm_token: $trip->customer->fcm_token,
                title: translate(key: $push['title'], locale: $trip?->customer?->current_language_key),
                description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, dropOffLocation: $trip->coordinate->destination_address, locale: $trip?->customer?->current_language_key),
                status: $push['status'],
                ride_request_id: $request['trip_request_id'],
                type: $trip['type'],
                notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                action: $push['action'],
                user_id: $trip->customer->id
            );
        }
        try {
            checkReverbConnection() && DriverTripStartedEvent::broadcast($trip);
        } catch (\Exception $exception) {

        }

        return response()->json(responseFormatter(DEFAULT_STORE_200));
    }

    public function trackLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'required',
            'longitude' => 'required',
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        \Modules\UserManagement\Service\LastPosition::keep(auth('api')->user(), $request->latitude, $request->longitude);

        return response()->json(responseFormatter(DEFAULT_STORE_200));
    }

    public function rideDetails(Request $request, $trip_request_id): JsonResponse
    {
        $criteria = ['id' => $trip_request_id];
        $withAvgRelations = [['customerReceivedReviews', 'rating']];
        if (!is_null($request->type) && $request->type == 'overview') {
            $relations = ['customer' => [], 'vehicleCategory' => [], 'tripStatus' => [], 'time' => [], 'coordinate' => [], 'fee' => [], 'parcel' => [], 'parcelUserInfo' => [], 'parcelRefund' => [], 'fare_biddings' => [['driver_id', '=', auth('api')->id()]]];
            $overViewCriteria = array_merge($criteria, ['current_status' => PENDING]);
            $data = $this->tripRequestService->findOneBy(criteria: $overViewCriteria, withAvgRelations: $withAvgRelations, relations: $relations);
            if (!$data) {
                return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
            }
            if (!is_null($data)) {
                $resource = TripRequestResource::make($data);

                return response()->json(responseFormatter(DEFAULT_200, $resource));
            }
        } else {
            $relations = ['customer', 'vehicleCategory', 'tripStatus', 'time', 'coordinate', 'fee', 'parcel', 'parcelUserInfo', 'parcelRefund'];
            $data = $this->tripRequestService->findOneBy(criteria: $criteria, withAvgRelations: $withAvgRelations, relations: $relations);
            if ($data && auth('api')->id() == $data->driver_id) {
                $resource = TripRequestResource::make($data->append('distance_wise_fare'));

                return response()->json(responseFormatter(DEFAULT_200, $resource));
            }
        }

        return response()->json(responseFormatter(DEFAULT_404), 403);
    }

    public function pendingRideList(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric',
            'offset' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $user = $this->userService->findOneBy(
            criteria: ['id' => auth('api')->id()],
            relations: ['driverDetails', 'vehicle']
        );

        if ($user->driverDetails->is_online != 1) {
            return response()->json(responseFormatter(DRIVER_UNAVAILABLE_403), 403);
        }

        if (!$user->is_active) {
            return response()->json(responseFormatter(ACCOUNT_SUSPEND_OR_PAUSE), 403);
        }
        // Paused (cash limit, safety): no requests to show, since accepting is refused.
        if ($user->driverDetails->isCurrentlyPaused()) {
            return response()->json(responseFormatter(constant: DEFAULT_200, content: [], limit: $request->limit, offset: $request->offset));
        }

        if (!$this->driverAvailabilityScheduleService->isAvailableNow($user->id)) {
            return response()->json(responseFormatter(DRIVER_SCHEDULE_UNAVAILABLE_403), 403);
        }

        $vehicle = $user->vehicle;
        if (is_null($vehicle)) {
            return response()->json(responseFormatter(VEHICLE_NOT_REGISTERED_404, content: []), 403);
        }

        if ($vehicle->is_active == 0) {
            return response()->json(responseFormatter(VEHICLE_NOT_APPROVED_OR_ACTIVE_404, content: []), 403);
        }

        $maxParcel = businessConfig('maximum_parcel_request_accept_limit', DRIVER_SETTINGS);
        $parcelStatus = (bool)($maxParcel->value['status'] ?? false);
        $parcelLimit = (int)($maxParcel->value['limit'] ?? 0);

        $location = $this->userLastLocationService->findOneBy(['user_id' => $user->id]);
        if (!$location || !$vehicle) {
            return response()->json(responseFormatter(DEFAULT_200, content: ''));
        }

        $baseData = array_merge($validator->validated(), [
            'driver_locations' => $location,
            'vehicle_category_id' => $vehicle->category_id,
            'ride_count' => $user->driverDetails->ride_count ?? 0,
            'parcel_count' => $user->driverDetails->parcel_count ?? 0,
            'parcel_follow_status' => $parcelStatus,
            'max_parcel_request_accept_limit_count' => $parcelLimit,
        ]);

        $acceptedTrip = $this->tripRequestService->findOneBy(criteria: [
            'driver_id' => $user->id,
            'type' => RIDE_REQUEST,
            'current_status' => OUT_FOR_PICKUP,
            'ride_request_type' => 'regular'
        ]);

        if ($acceptedTrip) {
            $data = array_merge($baseData, ['no_more_regular_ride' => true]);
            return $this->tripRequestService->pendingRideResponse($data, $request);
        }

        $ongoingTrip = $this->tripRequestService->findOneBy(criteria: ['driver_id' => $user->id, 'type' => RIDE_REQUEST, 'current_status' => ONGOING], relations: ['coordinate', 'driver.lastLocations']);

        if ($ongoingTrip) {
            $coordinates = json_decode($ongoingTrip->coordinate, true);
            $distance = distanceCalculator([
                'from_longitude' => $ongoingTrip->driver->lastLocations->longitude,
                'from_latitude' => $ongoingTrip->driver->lastLocations->latitude,
                'to_longitude' => $coordinates['destination_coordinates']['coordinates'][0],
                'to_latitude' => $coordinates['destination_coordinates']['coordinates'][1],
            ]);

            $data = ($distance * 1.5) > 1
                ? array_merge($baseData, ['no_more_regular_ride' => true])
                : $baseData;

            return $this->tripRequestService->pendingRideResponse($data, $request);
        }

        return $this->tripRequestService->pendingRideResponse($baseData, $request);
    }

    public function returnedParcel(Request $request)
    {

        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'otp' => 'required|min:4|max:4',
        ]);

        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request->trip_request_id, 'type' => PARCEL], relations: ['driver', 'driver.driverDetails', 'driver.lastLocations', 'time', 'coordinate', 'fee', 'parcelRefund']);

        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if ($trip->driver_id != auth('api')->id()) {
            return response()->json(responseFormatter(DEFAULT_404), 403);
        }
        if ($trip->current_status == RETURNED) {
            return response()->json(responseFormatter(TRIP_STATUS_RETURNED_403), 403);
        }
        if ($trip->otp !== $request['otp']) {

            return response()->json(responseFormatter(OTP_MISMATCH_404), 403);
        }
        DB::beginTransaction();
        if (($trip?->fee?->cancelled_by == CUSTOMER || (businessConfig('do_not_charge_customer_return_fee')?->value ?? 0) == 0 && businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) && $trip?->parcel?->payer == 'sender' && $trip->due_amount > 0) {
            $this->cashReturnFeeTransaction($trip);
        }

        if (($trip?->fee?->cancelled_by == CUSTOMER || (businessConfig('do_not_charge_customer_return_fee')?->value ?? 0) == 0 && businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) && $trip?->parcel?->payer == 'receiver' && $trip->due_amount > 0) {
            $this->cashTransaction($trip, true);
            $this->cashReturnFeeTransaction($trip);
        }
        if ($trip?->fee?->cancelled_by == CUSTOMER) {
            $trip->payment_status = PAID;
        }
        $trip->due_amount = 0;
        $trip->current_status = RETURNED;
        $trip->save();
        $trip->tripStatus()->update([
            RETURNED => now()
        ]);
        $trip->lateReturnPenaltyNotification()->delete();
        DB::commit();
        $this->returnTimeExceedFeeTransaction($trip);
        //set driver availability_status as on_trip
        $driverDetails = $this->driverDetailService->findOneBy(criteria: ['user_id' => $trip->driver_id]);
        $driverDetails->parcel_count = max(0, $driverDetails->parcel_count - 1);
        $driverDetails->save();
        $push = getNotification('parcel_returned');
        sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
            title: translate(key: $push['title'], locale: $trip->customer->current_language_key),
            description: textVariableDataFormat(value: $push['description'], parcelId: $trip->ref_id, customerName: $trip->customer->first_name . ' ' . $trip->customer->last_name, locale: $trip->customer->current_language_key),
            status: $push['status'],
            ride_request_id: $request->trip_request_id,
            type: $trip->type,
            notification_type: 'parcel',
            action: $push['action'],
            user_id: $trip->customer->id
        );

        return response()->json(responseFormatter(DEFAULT_UPDATE_200, TripRequestResource::make($trip)));
    }

    public function tripOverview(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'filter' => ['required', Rule::in([TODAY, THIS_WEEK, LAST_WEEK])],
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        return $this->tripRequestService->tripOverview(data: $validator->validated());
    }

    public function ignoreTripNotification(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $this->tempTripNotificationService->deleteBy(criteria: ['trip_request_id' => $request->trip_request_id, 'user_id' => auth('api')->id()]);

        return response()->json(responseFormatter(DEFAULT_UPDATE_200));
    }

    public function rideStatusUpdate(Request $request)
    {
        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request->trip_request_id], relations: ['customer', 'tripStatus']);
        $requireDeliveryProof = $trip && $trip->is_parcel_delivery_proof_enabled && $trip->type == PARCEL && $request->status == COMPLETED;

        $rules = [
            'status' => 'required',
            'trip_request_id' => 'required',
            'return_time' => 'sometimes',
            // Why the driver cancels: it was not in the list, so it was dropped and nobody ever saw it.
            'cancel_reason' => 'nullable|string|max:500',
        ];
        if ($requireDeliveryProof) {
            $rules['delivery_proof_images'] = 'required|array|min:1';
            $rules['delivery_proof_images.*'] = 'image|mimes:' . str_replace(['.', ' '], '', IMAGE_ACCEPTED_EXTENSIONS) . '|max:' . convertBytesToKiloBytes(maxUploadSize('image'));
        }
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if ($trip->driver_id != auth('api')->id()) {
            return response()->json(responseFormatter(DEFAULT_400), 403);
        }
        if ($trip->current_status == 'cancelled') {
            return response()->json(responseFormatter(TRIP_STATUS_CANCELLED_403), 403);
        }
        if ($trip->current_status == 'completed') {
            return response()->json(responseFormatter(TRIP_STATUS_COMPLETED_403), 403);
        }
        if ($trip->current_status == RETURNING) {
            return response()->json(responseFormatter(TRIP_STATUS_RETURNING_403), 403);
        }
        if ($trip->is_paused) {
            if (in_array($request->status, [COMPLETED, CANCELLED])) {
                // Completing or cancelling ends the waiting; it is charged.
                $this->tripRequestService->closeOpenPause($trip);
            } else {
                return response()->json(responseFormatter(TRIP_REQUEST_PAUSED_404), 403);
            }
        }

        $uploadedDeliveryImages = [];
        if ($requireDeliveryProof) {
            foreach ((array)$request->file('delivery_proof_images') as $image) {
                try {
                    $fileName = fileUploader('trip/parcel/proof/delivery/', $image->getClientOriginalExtension(), $image);
                } catch (ImageUploadException) {
                    continue;
                }
                if ($fileName) {
                    $uploadedDeliveryImages[] = $fileName;
                }
            }

            if (empty($uploadedDeliveryImages)) {
                return response()->json(responseFormatter(constant: DEFAULT_400,
                    errors: [
                        ['error_code' => 'delivery_proof_images',
                            'message' => translate( Str::plural('image', count((array)$request->file('delivery_proof_images'))) . ' corrupted')
                        ]]), 403);
            }
        }

        $dataToBeMerged = ['trip' => $trip, 'require_delivery_proof' => $requireDeliveryProof];
        if ($requireDeliveryProof) {
            $dataToBeMerged['upload_delivery_images'] = $uploadedDeliveryImages;
        }

        $shouldRebook = $this->tripRequestService->isSmartRebookingEligible(trip: $trip, status: $request->status);
        $statusBeforeUpdate = $trip->current_status;

        try {
            $data = $this->tripRequestService->updateRideStatus(data: array_merge($validator->validated(), $dataToBeMerged));
        } catch (\Throwable $e) {
            foreach ($uploadedDeliveryImages as $fileName) {
                fileRemover('trip/parcel/proof/delivery/', $fileName);
            }
            return response()->json(responseFormatter(constant: DEFAULT_400), 403);
        }
        if (!$data) {
            foreach ($uploadedDeliveryImages as $fileName) {
                fileRemover('trip/parcel/proof/delivery/', $fileName);
            }
            return response()->json(responseFormatter(constant: [ 'response_code' => 'drop_off_location_not_found_404',
                'message' => translate('Drop off location not found')]), 403);
        }

        // A paid booking deposit stays on the booking: the ride is offered to other drivers
        // and the deposit goes with it. Nothing to offer: it is given back.
        $carryDeposit = $request->status == CANCELLED && $shouldRebook && app(TripDepositService::class)->holdsPaid($trip->id);
        if ($request->status == CANCELLED && !$carryDeposit) {
            app(TripDepositService::class)->onTripCancelled($trip->id, 'driver', $statusBeforeUpdate);
        }
        // E-Ride Move: nothing is paid in the app; the deposit is the booking fee.
        if ($trip->is_move && ($request->status == COMPLETED || ($request->status == CANCELLED && $statusBeforeUpdate == ONGOING))) {
            app(\Modules\TripManagement\Service\MoveTripService::class)->settle($trip);
        }

        $rebookedTrip = $shouldRebook ? $this->tripRequestService->rebookCancelledTrip($trip, auth('api')->id()) : null;
        if ($carryDeposit && (!$rebookedTrip || !app(TripDepositService::class)->carryOver($trip->id, $rebookedTrip))) {
            $carryDeposit = false;
            app(TripDepositService::class)->onTripCancelled($trip->id, 'driver', $statusBeforeUpdate);
        }

        $tripType = $trip->type == PARCEL ? PARCEL : ($trip->ride_request_type == SCHEDULED ? 'schedule_ride' : 'trip');
        //Get status wise notification message
        if ($this->isStoreOrderTrip($trip)) {
            // A Food & Shops delivery: StoreOrderService::syncFromTrip sends the
            // customer food-specific pushes (delivered, delivery failed), and a
            // rider dropping it before pickup is replaced without bothering them.
        } elseif ($request->status == 'cancelled' && $trip->type == PARCEL && !$rebookedTrip) {
            $push = getNotification(key: 'parcel_canceled_after_trip_started', group: 'customer');
            sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
                title: translate(key: $push['title'], locale: $trip->customer->current_language_key),
                description: textVariableDataFormat(value: $push['description'], parcelId: $trip->ref_id, approximateAmount: $trip->paid_fare, locale: $trip->customer->current_language_key),
                status: $push['status'],
                ride_request_id: $request['trip_request_id'],
                type: $trip->type,
                notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                action: $push['action'],
                user_id: $trip->customer->id
            );
        } elseif ($rebookedTrip && $trip->ride_request_type == SCHEDULED) {
            // Not the "finding a driver" screen: the ride is still ahead.
            $locale = $trip->customer->current_language_key;
            $when = Carbon::parse($trip->scheduled_at);
            $vars = ['time' => $when->isToday() ? $when->format('H:i') : $when->format('D d M, H:i')];
            sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
                title: translate(key: 'Your driver cancelled', locale: $locale),
                description: $carryDeposit
                    ? translate(key: 'Your ride at {time} is still booked and we are finding you another driver. Your deposit carries over.', replace: $vars, locale: $locale)
                    : translate(key: 'Your ride at {time} is still booked and we are finding you another driver.', replace: $vars, locale: $locale),
                status: 1,
                ride_request_id: $rebookedTrip->id,
                type: $trip->type,
                notification_type: 'trip',
                action: 'scheduled_rebooked',
                user_id: $trip->customer->id,
                notificationData: ['new_trip_id' => $rebookedTrip->id],
            );
        } elseif ($rebookedTrip) {
            $push = getNotification(key: 'searching_for_rider', group: 'customer');
            $locale = $trip->customer->current_language_key;
            sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
                title: $carryDeposit ? translate(key: 'Your driver cancelled', locale: $locale) : translate(key: $push['title'], locale: $locale),
                description: $carryDeposit
                    ? translate(key: 'We are finding you another driver. Your deposit stays on the booking: nothing more to pay now.', locale: $locale)
                    : textVariableDataFormat(value: $push['description'], locale: $locale),
                status: $carryDeposit ? 1 : $push['status'],
                ride_request_id: $rebookedTrip->id,
                type: $trip->type,
                notification_type: $trip->type == PARCEL ? 'parcel' : 'trip',
                action: $push['action'],
                user_id: $trip->customer->id,
                notificationData: [
                    'new_trip_id' => $rebookedTrip->id,
                ]
            );
        } else {
            $rideRequestType = $trip->ride_request_type == SCHEDULED ? 'schedule_ride_' : 'trip_';
            $action = $request->status == 'cancelled' ? $rideRequestType . 'canceled' : $rideRequestType . $request->status;
            $push = getNotification($action);
            sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
                title: translate(key: $push['title'], locale: $trip->customer->current_language_key),
                description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, sentTime: pushSentTime($trip->updated_at), locale: $trip->customer->current_language_key),
                status: $push['status'],
                ride_request_id: $request['trip_request_id'],
                type: $trip->type,
                notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                action: $push['action'],
                user_id: $trip->customer->id
            );
        }

        if (checkReverbConnection()) {
            try {
                $request->status == COMPLETED && DriverTripCompletedEvent::broadcast($trip);
                $request->status == CANCELLED && DriverTripCancelledEvent::broadcast($trip, $rebookedTrip?->id);
            } catch (\Exception $exception) {

            }
        }

        // Only what identifies the update: the full trip model drags in the
        // customer's other trips (with their OTP codes) and account fields.
        return response()->json(responseFormatter(DEFAULT_UPDATE_200, [
            'id' => $data->id ?? $request['trip_request_id'],
            'ref_id' => $data->ref_id ?? null,
            'current_status' => $data->current_status ?? $request->status,
            'type' => $data->type ?? null,
        ]));
    }

    public function requestAction(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'action' => 'required|in:accepted,rejected',
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $user = auth('api')->user()->load(['driverDetails', 'lastLocations', 'userAccount']);
        if ($user->driverDetails->isCurrentlyPaused() || !$user->is_active)
        {
            return response()->json(responseFormatter(ACCOUNT_SUSPEND_OR_PAUSE), 403);
        }

        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request->trip_request_id], relations: ['driver.vehicle.category', 'coordinate']);
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        $user_status = $user->driverDetails->availability_status;
        if ($user_status == 'unavailable' || !$user->driverDetails->is_online) {
            return response()->json(responseFormatter(constant: DRIVER_UNAVAILABLE_403), 403);
        }
        if (in_array($trip->current_status, [ACCEPTED, OUT_FOR_PICKUP]) && $trip->driver_id != $user->id) {
            return response()->json(responseFormatter(TRIP_REQUEST_DRIVER_403), 403);
        }
        if (in_array($trip->current_status, [ACCEPTED, OUT_FOR_PICKUP]) && $trip->driver_id == $user->id) {

            return response()->json(responseFormatter(DEFAULT_UPDATE_200));
        }
        if ($trip->driver_id && $trip->driver_id != $user->id) {
            return response()->json(responseFormatter(TRIP_REQUEST_DRIVER_403), 403);
        }

        if ($request['action'] == ACCEPTED && $trip->is_female_driver_requested
            && (bool)(businessConfig(key: 'female_only_ride_service', settingsType: TRIP_SETTINGS)?->value ?? 0)
            && $user->gender !== GENDER_FEMALE) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'female_driver_only_403',
                'message' => translate(key: 'Only female drivers can accept this trip', locale: $user?->current_language_key),
            ]), 403);
        }

        $estimatedTime = (float)$trip->time->estimated_time ?? 0;
        $estimatedDistance = (float)$trip->estimated_distance ?? 0;
        $avgKmPerMinute = $estimatedTime > 0 ? ($estimatedDistance / $estimatedTime) * 1.5 : 0;

        if (!$this->tripRequestService->canDriverAcceptRegularTrip(user: $user, trip: $trip, estimatedDistance: $estimatedDistance, avgKmPerMinute: $avgKmPerMinute)) {
            $scheduledAt = Carbon::parse($user->getDriverAcceptedScheduledTrip()->scheduled_at);
            return response()->json(responseFormatter(constant: [
                'response_code' => 'trip_cannot_be_accepted_403',
                'message' => translate(key: 'You have a scheduled trip in :timeDifference minutes', replace: ['timeDifference' => $scheduledAt->diffInMinutes(now())], locale: $user?->current_language_key),
            ]), 403);
        }

        if (!$this->tripRequestService->canDriverAcceptScheduledTrip(user: $user, trip: $trip, estimatedDistance: $estimatedDistance, avgKmPerMinute: $avgKmPerMinute)) {
            $scheduledAt = Carbon::parse($trip->scheduled_at);
            return response()->json(responseFormatter(constant: [
                'response_code' => 'trip_cannot_be_accepted_403',
                'message' => now()->lt($scheduledAt) ? translate(key: 'You will not be able to reach the pickup location in :timeDifference minutes', replace: ['timeDifference' => $scheduledAt->diffInMinutes(now())], locale: $user?->current_language_key) : translate('Your current trip has not ended yet'),
            ]), 403);
        }

        if ($request['action'] != ACCEPTED) {
            if (get_cache('bid_on_fare') ?? 0) {
                $allBidding = $this->fareBiddingService->getBy(criteria: ['trip_request_id' => $request['trip_request_id'], 'driver_id' => $user?->id]);
                if (count($allBidding) > 0) {
                    $push = getNotification('driver_canceled_ride_request');
                    sendDeviceNotification(
                        fcm_token: $trip->customer->fcm_token,
                        title: translate(key: $push['title'], locale: $trip->customer->current_language_key),
                        description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, sentTime: pushSentTime($trip->updated_at), locale: $trip->customer->current_language_key),
                        status: $push['status'],
                        ride_request_id: $trip->id,
                        type: $trip->type,
                        notification_type: 'trip',
                        action: $push['action'],
                        user_id: $trip->customer->id
                    );
                    $this->fareBiddingService->deleteBy(criteria: ['trip_request_id' => $request['trip_request_id'], 'driver_id' => $user?->id]);
                }
            }

            $data = $this->tempTripNotificationService->findOneBy(criteria: ['trip_request_id' => $request['trip_request_id'], 'user_id' => auth('api')->id()]);
            if ($data) {
                $data->delete();
            }
            $this->rejectedDriverRequestService->create([
                'trip_request_id' => $request['trip_request_id'],
                'user_id' => $user?->id
            ]);
            return response()->json(responseFormatter(constant: DEFAULT_UPDATE_200));
        }

        if (!$this->driverAvailabilityScheduleService->isDriverAvailableForTrip($user->id, $trip)) {
            return response()->json(responseFormatter(constant: DRIVER_SCHEDULE_UNAVAILABLE_403), 403);
        }
        // A scheduled ride whose deposit (asked at booking) is not paid yet is not confirmed.
        if (app(TripDepositService::class)->awaitingAtBooking($trip)) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'not_confirmed',
                'message' => translate(key: 'The customer has not confirmed this ride yet.', locale: $user?->current_language_key)]]), 403);
        }

        $env = env('APP_MODE');
        $otp = $env != "live" ? '0000' : rand(1000, 9999);

        if (!($user_status == 'available' || $user_status == 'on_bidding')) {
            return response()->json(responseFormatter(DRIVER_403), 403);
        }
        if ($trip->current_status !== PENDING) {
            return response()->json(responseFormatter(DRIVER_REQUEST_ACCEPT_TIMEOUT_408), 403);
        }
        // A city that asks its own papers of drivers.
        if (!\Modules\UserManagement\Service\DriverPresence::mayWork((string)$user->id, $trip->zone_id)) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'city_papers_403',
                'message' => translate(key: 'To take trips in {city}, send the papers this city asks for first.', replace: [
                    'city' => \Modules\ZoneManagement\Lib\Cities::label(\Modules\ZoneManagement\Lib\Cities::ofZone($trip->zone_id), $user?->current_language_key) ?? ''], locale: $user?->current_language_key),
            ]), 403);
        }
        // A store's delivery held for the riders it chose (an old notification, another phone).
        if (!\Modules\TripManagement\Lib\TripReservation::allows($trip, (string)$user->id)) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'trip_cannot_be_accepted_403',
                'message' => translate(key: 'This delivery is kept for the riders the shop chose.', locale: $user?->current_language_key),
            ]), 403);
        }
        // One regular ride at a time: the pending list already hides new ones while a
        // pickup is under way, but an old notification or a double tap could still accept.
        if ($trip->type == RIDE_REQUEST && $trip->ride_request_type != SCHEDULED
            && \Modules\TripManagement\Entities\TripRequest::where('driver_id', $user->id)
                ->where('type', RIDE_REQUEST)->where('ride_request_type', '!=', SCHEDULED)
                ->whereIn('current_status', [ACCEPTED, OUT_FOR_PICKUP])
                ->where('id', '!=', $trip->id)->exists()) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'trip_cannot_be_accepted_403',
                'message' => translate(key: 'Finish picking up your current customer first.', locale: $user?->current_language_key),
            ]), 403);
        }
        $bid_on_fare = get_cache('bid_on_fare') ?? 0;
        $attributes = [
            'driver_id' => $user->id,
            'otp' => $otp,
            'vehicle_id' => $user->vehicle->id,
            'vehicle_category_id' => $user->vehicle->category_id,
            'current_status' => ACCEPTED,
            'trip_status' => ACCEPTED,
        ];
        if ($bid_on_fare) {
            $bidding = $this->fareBiddingService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id, 'driver_id' => $user->id, 'is_ignored' => 0]);
            if ($bidding) {
                return response()->json(responseFormatter(constant: BIDDING_SUBMITTED_403), 403);
            }
            if ($trip->estimated_fare != $trip->actual_fare) {
                $attributes['actual_fare'] = $trip->actual_fare;
            }

        }
        $driverArrivalTime = getRoutes(
            originCoordinates: [
                $trip->coordinate->pickup_coordinates->latitude,
                $trip->coordinate->pickup_coordinates->longitude
            ],
            destinationCoordinates: [
                $user->lastLocations->latitude,
                $user->lastLocations->longitude
            ],
            drivingMode: resolveDrivingMode($trip?->vehicleCategory?->type)
        );

        if (array_key_exists('error', $driverArrivalTime)) {
            return response()->json(responseFormatter(constant: [ 'response_code' => 'route_not_found_404',
                'message' => translate('No available route from your current location to the pickup address.')]), 403);
        }
        $attributes['driver_arrival_time'] = (double)($driverArrivalTime[0]['duration']) / 60;
        DB::beginTransaction();
        try {
            $lockedTrip = $this->tripRequestService->getLockedTrip(data: ['id' => $request->trip_request_id]);

            // Read again under the row lock: another driver may have won it, or the
            // customer cancelled, while the route was being asked for.
            if (!$lockedTrip) {
                DB::rollBack();
                return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
            }
            if ($lockedTrip->driver_id) {
                DB::rollBack();
                return response()->json(responseFormatter(constant: TRIP_REQUEST_DRIVER_403), 403);
            }
            if ($lockedTrip->current_status !== PENDING) {
                DB::rollBack();
                return response()->json(responseFormatter(DRIVER_REQUEST_ACCEPT_TIMEOUT_408), 403);
            }

            // The customer's raised fare, kept as this driver's bid (only once the trip is really theirs).
            if ($bid_on_fare && $lockedTrip->estimated_fare != $lockedTrip->actual_fare) {
                $this->fareBiddingService->create(data: [
                    'trip_request_id' => $request['trip_request_id'],
                    'driver_id' => $user->id,
                    'customer_id' => $lockedTrip->customer_id,
                    'bid_fare' => $lockedTrip->actual_fare
                ]);
            }
            $trip = $this->tripRequestService->updateTripRequestAction(attributes: $attributes, trip: $lockedTrip);
            DB::commit();
        } catch (\Exception $exception) {
            DB::rollBack();
            throw $exception;
        }
        Cache::put($trip->id, ACCEPTED, now()->addHour());

        $data = $this->tempTripNotificationService->getData(data: ['trip_request_id' => $request->trip_request_id]);
        if (!empty($data)) {
            $push = getNotification('another_driver_assigned');
            $notification = [
                'title' => $push['title'],
                'description' => $push['description'],
                'status' => $push['status'],
                'ride_request_id' => $trip->id,
                'type' => $trip->type,
                'notification_type' => $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                'action' => $push['action'],
                'replace' => ['tripId' => $trip->ref_id]
            ];
            // Once the answer has left: nobody waits for thirty phones to ring.
            \App\Lib\AfterAnswer::tell($notification, $data, AnotherDriverTripAcceptedEvent::class, $trip);

            $this->tempTripNotificationService->deleteBy(criteria: ['trip_request_id' => $request->trip_request_id, 'user_id' => $user->id]);
        }

        if ($trip->type == PARCEL && $trip->parcelUserInfo?->firstWhere('user_type', RECEIVER)?->contact_number && businessConfig('parcel_tracking_message')?->value && businessConfig('parcel_tracking_status')?->value && businessConfig('parcel_tracking_status')?->value == 1) {
            $parcelTemplateMessage = businessConfig('parcel_tracking_message')?->value;
            $smsTemplate = smsTemplateDataFormat(
                value: $parcelTemplateMessage,
                customerName: $trip->parcelUserInfo?->firstWhere('user_type', RECEIVER)?->name,
                parcelId: $trip->ref_id,
                trackingLink: route('track-parcel', $trip->ref_id)
            );
            try {
                self::send($trip->parcelUserInfo?->firstWhere('user_type', RECEIVER)?->contact_number, $smsTemplate);
            } catch (\Exception $exception) {

            }
        }

        $this->rejectedDriverRequestService->deleteBy(criteria: ['trip_request_id' => $request->trip_request_id]);
        $deposit = app(TripDepositService::class)->open($trip);
        $push = $trip->ride_request_type == SCHEDULED ? getNotification('schedule_trip_accepted_by_driver') : getNotification('driver_on_the_way');
        [$depositTitle, $depositBody] = $deposit ? app(TripDepositService::class)->acceptPush($trip, $deposit) : [null, null];
        $this->isStoreOrderTrip($trip) || sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
            title: $depositTitle ?? translate(key: $push['title'], locale: $trip->customer->current_language_key),
            description: $depositBody ?? textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, vehicleCategory: $trip->driver->vehicle->category->name, pickUpLocation: $trip->coordinate->pickup_address, locale: $trip->customer->current_language_key),
            status: $push['status'],
            ride_request_id: $request['trip_request_id'],
            type: $trip->type,
            notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
            action: $push['action'],
            user_id: $trip->customer->id,
            // The customer has a few minutes to pay: their phone rings like a call.
            notificationData: $deposit?->isAwaiting() ? ['extra' => app(TripDepositService::class)->ring($trip, $deposit)] : []
        );
        $this->tripRequestService->sendDriverIdentityVerificationPush($trip);
        // The driver hears of a pause or a fresh danger report at the pickup or destination.
        $acceptedId = $trip->id;
        app()->terminating(fn() => app(\Modules\TripManagement\Service\ScheduledRideService::class)->safetyCheck($acceptedId, null, ['driver']));
        try {
            checkReverbConnection() && DriverTripAcceptedEvent::broadcast($trip);
        } catch (\Exception $exception) {

        }
        return response()->json(responseFormatter(constant: DEFAULT_UPDATE_200));
    }

    public function bid(Request $request): JsonResponse
    {
        $user = auth('api')->user()->load(['driverDetails', 'lastLocations']);
        if ($user->driverDetails->availability_status != 'available' || $user->driverDetails->is_online != 1) {

            return response()->json(responseFormatter(constant: DRIVER_UNAVAILABLE_403), 403);
        }

        if ($user->driverDetails->isCurrentlyPaused() || !$user->is_active)
        {
            return response()->json(responseFormatter(ACCOUNT_SUSPEND_OR_PAUSE), 403);
        }

        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'bid_fare' => 'numeric|max:99999999',
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request->trip_request_id], relations: ['customer']);
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if ($trip->is_move) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'move', 'message' => translate('The price of a move is agreed with the customer in person.')]]), 403);
        }
        if ($trip->is_health_ride || $trip->drop_fare_id) {
            // Health rides use the normal fare and drop fares a fixed price: no bidding on either.
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'no_bidding', 'message' => translate(key: 'This ride has a fixed price. Accept it to take it.', locale: $user?->current_language_key)]]), 403);
        }

        if (!$this->driverAvailabilityScheduleService->isDriverAvailableForTrip($user->id, $trip)) {
            return response()->json(responseFormatter(constant: DRIVER_SCHEDULE_UNAVAILABLE_403), 403);
        }

        if ($trip->driver_id) {

            return response()->json(responseFormatter(constant: TRIP_REQUEST_DRIVER_403), 403);
        }
        if ($trip->is_female_driver_requested
            && (bool)(businessConfig(key: 'female_only_ride_service', settingsType: TRIP_SETTINGS)?->value ?? 0)
            && $user->gender !== GENDER_FEMALE) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'female_driver_only_403',
                'message' => translate(key: 'Only female drivers can accept this trip', locale: $user?->current_language_key),
            ]), 403);
        }
        $bidding = $this->fareBiddingService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id, 'driver_id' => $user->id]);
        if ($bidding) {

            return response()->json(responseFormatter(constant: BIDDING_SUBMITTED_403), 403);
        }

        $estimatedTime = (float)$trip->time->estimated_time ?? 0;
        $estimatedDistance = (float)$trip->estimated_distance ?? 0;
        $avgKmPerMinute = $estimatedTime > 0 ? ($estimatedDistance / $estimatedTime) * 1.5 : 0;

        if (!$this->tripRequestService->canDriverAcceptRegularTrip(user: $user, trip: $trip, estimatedDistance: $estimatedDistance, avgKmPerMinute: $avgKmPerMinute)) {
            $scheduledAt = Carbon::parse($user->getDriverAcceptedScheduledTrip()->scheduled_at);
            return response()->json(responseFormatter(constant: [
                'response_code' => 'trip_cannot_be_accepted_403',
                'message' => translate(key: 'You have a scheduled trip in :timeDifference minutes', replace: ['timeDifference' => $scheduledAt->diffInMinutes(now())], locale: $user?->current_language_key),
            ]), 403);
        }

        if (!$this->tripRequestService->canDriverAcceptScheduledTrip(user: $user, trip: $trip, estimatedDistance: $estimatedDistance, avgKmPerMinute: $avgKmPerMinute)) {
            $scheduledAt = Carbon::parse($trip->scheduled_at);
            return response()->json(responseFormatter(constant: [
                'response_code' => 'trip_cannot_be_accepted_403',
                'message' => now()->lt($scheduledAt) ? translate(key: 'You will not be able to reach the pickup location in :timeDifference minutes', replace: ['timeDifference' => $scheduledAt->diffInMinutes(now())], locale: $user?->current_language_key) : translate('Your current trip has not ended yet'),
            ]), 403);
        }

        $this->fareBiddingService->create(data: [
            'trip_request_id' => $request['trip_request_id'],
            'driver_id' => $user->id,
            'customer_id' => $trip->customer_id,
            'bid_fare' => $request['bid_fare']
        ]);

        $push = getNotification('received_new_bid');
        sendDeviceNotification(
            fcm_token: $trip->customer->fcm_token,
            title: translate(key: $push['title'], locale: $trip->customer->current_language_key),
            description: textVariableDataFormat(value: $push['description'], tripId: $trip->id, approximateAmount: getCurrencyFormat($request['bid_fare']), locale: $trip->customer->current_language_key),
            status: $push['status'],
            ride_request_id: $trip->id,
            type: $trip->type,
            action: $push['action'],
            user_id: $trip->customer->id
        );

        return response()->json(responseFormatter(constant: BIDDING_ACTION_200));
    }

    public function storeScreenshot(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'file' => 'required|mimes:jpg,png,webp'
        ]);

        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $this->tripRequestService->storeScreenshot($request->all());

        return response()->json(responseFormatter(DEFAULT_200));
    }

    public function updateToOutForPickup($tripId): JsonResponse
    {
        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $tripId, 'type' => RIDE_REQUEST, 'current_status' => ACCEPTED, 'ride_request_type' => SCHEDULED]);
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        $driverOngoingTrip = $this->tripRequestService->findOneBy(criteria: ['driver_id' => auth('api')->id(), 'type' => RIDE_REQUEST, 'current_status' => ONGOING]);
        if ($driverOngoingTrip) {
            return response()->json(responseFormatter(constant: TRIP_STATUS_ONGOING_403), 403);
        }
        if (app(TripDepositService::class)->blocksStart($trip)) {
            return $this->depositPendingResponse();
        }
        $attributes = [
            'current_status' => 'out_for_pickup',
        ];
        DB::beginTransaction();
        $this->tripRequestService->update(id: $tripId, data: $attributes);
        $trip->tripStatus()->update([
            'out_for_pickup' => now()
        ]);
        DB::commit();
        // Over the websocket too (the app's "accepted" handler moves a ride due
        // soon to the live map): the push alone can be late or lost, and the
        // customer would never see the driver coming.
        try {
            checkReverbConnection() && DriverTripAcceptedEvent::broadcast($trip->fresh());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::info('Out-for-pickup broadcast failed', ['trip' => $tripId, 'error' => $e->getMessage()]);
        }
        if ($trip->customer->fcm_token && !$this->isStoreOrderTrip($trip)) {
            $push = getNotification('driver_on_the_way_to_pickup_location');
            sendDeviceNotification(
                fcm_token: $trip->customer->fcm_token,
                title: translate(key: $push['title'], locale: $trip?->customer?->current_language_key),
                description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, vehicleCategory: $trip->driver->vehicle->category->name, pickUpLocation: $trip->coordinate->pickup_address, locale: $trip?->customer?->current_language_key),
                status: $push['status'],
                ride_request_id: $tripId,
                type: $trip['type'],
                notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                action: $push['action'],
                user_id: $trip->customer->id
            );
        }

        return response()->json(responseFormatter(constant: DEFAULT_UPDATE_200));
    }

    /** The driver waits for the customer's booking deposit before setting off. */
    /**
     * A trip starts at its pickup: a driver starting it kilometres away charged the
     * customer from wherever the driver was. Judged only on a recent position. The
     * driver app does not report one while the phone stands still, and an old one
     * must never stop a driver who is really there. The margin also covers a phone
     * that reports only every few hundred metres while moving.
     */
    private function notAtPickupResponse($trip): ?JsonResponse
    {
        $pickup = $trip->coordinate?->pickup_coordinates;
        $location = $this->userLastLocationService->findOneBy(criteria: ['user_id' => $trip->driver_id]);
        if (!$pickup || !$location?->latitude || !$location->updated_at
            || $location->updated_at->lt(now()->subMinutes(self::FRESH_POSITION_MINUTES))) {
            return null;
        }
        $meters = haversineDistance((float)$location->latitude, (float)$location->longitude, (float)$pickup->latitude, (float)$pickup->longitude);
        $allowed = max((float)(businessConfig('driver_completion_radius', BUSINESS_SETTINGS)?->value ?? 0), self::START_MARGIN_METERS);
        if ($meters <= $allowed) {
            return null;
        }
        $distance = $meters >= 1000 ? number_format($meters / 1000, 1) . ' km' : (int)round($meters) . ' m';
        $message = translate(key: 'You are {distance} from the pickup. Go to the pickup to start the trip.', replace: ['distance' => $distance]);
        // Built here, not with responseFormatter: it translates the message again, and
        // every distance would become a new key in the language files.
        return response()->json([
            'response_code' => 'driver_not_at_pickup_403',
            'message' => $message,
            'total_size' => null, 'limit' => null, 'offset' => null, 'data' => null,
            // The driver app shows errors[0]; without one it was stuck on a spinner.
            'errors' => [['error_code' => translate('Not at the pickup'), 'message' => $message]],
        ], 403);
    }

    private const FRESH_POSITION_MINUTES = 2;
    private const START_MARGIN_METERS = 500;

    private function depositPendingResponse(): JsonResponse
    {
        // The driver app shows errors[0]; without one it was stuck on a spinner.
        return response()->json(responseFormatter(constant: [
            'response_code' => 'deposit_pending_403',
            'message' => 'Wait for the customer to pay the deposit before you set off.',
        ], errors: [[
            'error_code' => translate('Deposit not paid yet'),
            'message' => translate('Wait for the customer to pay the deposit before you set off.'),
        ]]), 403);
    }

    /**
     * A Food & Shops delivery. Its customer gets food-specific pushes from
     * StoreOrderService (rider assigned, on the way, delivered) instead of the
     * ride and parcel ones sent here.
     */
    private function isStoreOrderTrip($trip): bool
    {
        return \Modules\StoreManagement\Entities\StoreOrder::where('trip_request_id', $trip->id)->exists();
    }
}
