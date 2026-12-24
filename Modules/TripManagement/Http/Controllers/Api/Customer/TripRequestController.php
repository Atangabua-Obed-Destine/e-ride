<?php

namespace Modules\TripManagement\Http\Controllers\Api\Customer;

use App\Events\CustomerTripCancelledAfterOngoingEvent;
use App\Events\CustomerTripCancelledEvent;
use App\Jobs\ProcessPushNotifications;
use App\Jobs\SendPushNotificationJob;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Modules\BusinessManagement\Http\Requests\RideListRequest;
use Modules\FareManagement\Service\Interfaces\ParcelFareServiceInterface;
use Modules\FareManagement\Service\Interfaces\ParcelFareWeightServiceInterface;
use Modules\FareManagement\Service\Interfaces\SurgePricingServiceInterface;
use Modules\FareManagement\Service\Interfaces\TripFareServiceInterface;
use Modules\Gateways\Traits\Payment;
use Modules\ParcelManagement\Service\Interfaces\ParcelWeightServiceInterface;
use Modules\PromotionManagement\Service\Interfaces\CouponSetupServiceInterface;
use Modules\TransactionManagement\Traits\TransactionTrait;
use Modules\TripManagement\Http\Requests\GetEstimatedFaresOrNotRequest;
use Modules\TripManagement\Http\Requests\RideRequestCreate;
use Modules\TripManagement\Lib\CommonTrait;
use Modules\TripManagement\Lib\FareQuote;
use Modules\ZoneManagement\Lib\RideArea;
use Modules\TripManagement\Lib\CouponCalculationTrait;
use Modules\TripManagement\Service\Interfaces\FareBiddingServiceInterface;
use Modules\TripManagement\Service\Interfaces\RecentAddressServiceInterface;
use Modules\TripManagement\Service\Interfaces\RejectedDriverRequestServiceInterface;
use Modules\TripManagement\Service\Interfaces\TempTripNotificationServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestCoordinateServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestTimeServiceInterface;
use Modules\TripManagement\Transformers\FareBiddingResource;
use Modules\TripManagement\Transformers\TripRequestResource;
use Modules\TripManagement\Service\TripDepositService;
use Modules\UserManagement\Lib\LevelHistoryManagerTrait;
use Modules\UserManagement\Service\Interfaces\DriverDetailServiceInterface;
use Modules\UserManagement\Service\Interfaces\UserServiceInterface;
use Modules\UserManagement\Transformers\LastLocationResource;
use Modules\ZoneManagement\Service\Interfaces\ZoneServiceInterface;
use Modules\TripManagement\Lib\SearchSettings;
use Modules\TripManagement\Service\DemandGaps;
use Modules\ZoneManagement\Lib\Cities;

class TripRequestController extends Controller
{
    use CommonTrait, TransactionTrait, Payment, CouponCalculationTrait, LevelHistoryManagerTrait;

    protected $tripRequestService;
    protected $tempTripNotificationService;
    protected $fareBiddingService;
    protected $userService;
    protected $driverDetailService;
    protected $rejectedDriverRequestService;
    protected $couponService;
    protected $zoneService;
    protected $tripFareService;
    protected $parcelFareService;
    protected $parcelFareWeightService;
    protected $recentAddressService;
    protected $tripRequestTimeService;

    protected $tripRequestCoordinateService;

    protected $parcelWeightService;

    protected $surgePricingService;
    public function __construct(
        TripRequestServiceInterface           $tripRequestService,
        TempTripNotificationServiceInterface  $tempTripNotificationService,
        FareBiddingServiceInterface           $fareBiddingService,
        UserServiceInterface                  $userService,
        DriverDetailServiceInterface          $driverDetailService,
        RejectedDriverRequestServiceInterface $rejectedDriverRequestService,
        CouponSetupServiceInterface           $couponService,
        ZoneServiceInterface                  $zoneService,
        TripFareServiceInterface              $tripFareService,
        ParcelFareWeightServiceInterface      $parcelFareWeightService,
        ParcelFareServiceInterface            $parcelFareService,
        RecentAddressServiceInterface         $recentAddressService,
        TripRequestTimeServiceInterface       $tripRequestTimeService,
        TripRequestCoordinateServiceInterface $tripRequestCoordinateService,
        ParcelWeightServiceInterface          $parcelWeightService,
        SurgePricingServiceInterface $surgePricingService
    )
    {
        $this->tripRequestService = $tripRequestService;
        $this->tempTripNotificationService = $tempTripNotificationService;
        $this->fareBiddingService = $fareBiddingService;
        $this->userService = $userService;
        $this->driverDetailService = $driverDetailService;
        $this->rejectedDriverRequestService = $rejectedDriverRequestService;
        $this->couponService = $couponService;
        $this->zoneService = $zoneService;
        $this->tripFareService = $tripFareService;
        $this->parcelFareWeightService = $parcelFareWeightService;
        $this->parcelFareService = $parcelFareService;
        $this->recentAddressService = $recentAddressService;
        $this->tripRequestTimeService = $tripRequestTimeService;
        $this->tripRequestCoordinateService = $tripRequestCoordinateService;
        $this->parcelWeightService = $parcelWeightService;
        $this->surgePricingService = $surgePricingService;
    }


    public function createRideRequest(RideRequestCreate $request): JsonResponse
    {
        // The same booking sent again (a retry after a slow answer, a double tap):
        // the trip already made is the answer, not a second one. Bookings by one
        // customer take turns (trip.lock:customer), so the first is saved by now.
        if (!$request->trip_request_id && ($duplicate = $this->recentDuplicateBooking($request))) {
            return response()->json(responseFormatter(TRIP_REQUEST_STORE_200, new TripRequestResource($duplicate)));
        }

        if ($request->type == "ride_request" &&  $request->trip_request_id == null){
            if ($this->tripRequestService->hasIncompleteRegularRide(data: ['type' => RIDE_REQUEST, 'ride_request_type' => 'regular', 'customer_id' => auth('api')->id()])) {
                return response()->json(responseFormatter(INCOMPLETE_RIDE_403), 403);
            }
        }

        if ($request->trip_request_id) {
            $save_trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request['trip_request_id']]);
            // A new fare only while the trip still waits for a driver: never on one
            // a driver has just accepted at the old price.
            if (!$save_trip || $save_trip->customer_id != auth('api')->id()) {
                return response()->json(responseFormatter(TRIP_REQUEST_404), 403);
            }
            if ($save_trip->driver_id || $save_trip->current_status !== PENDING) {
                return response()->json(responseFormatter(constant: [
                    'response_code' => 'trip_not_pending_403',
                    'message' => translate('This trip already has a driver or has ended.'),
                ]), 403);
            }
            $pickup_point = $save_trip->coordinate->pickup_coordinates;
            $destination_point = $save_trip->coordinate->destination_coordinates;
        } else {
            $pickup_coordinates = json_decode($request['pickup_coordinates'], true);
            $destination_coordinates = json_decode($request['destination_coordinates'], true);
            $pickup_point = new Point($pickup_coordinates[0], $pickup_coordinates[1]);
            $destination_point = new Point($destination_coordinates[0], $destination_coordinates[1]);
        }

        // Is this trip possible, and in which ride area; if not, why (RideArea).
        $service = $request->type == PARCEL ? 'parcel' : (app(\Modules\TripManagement\Service\MoveTripService::class)->isMoveCategory($request->vehicle_category_id) ? 'move'
            : (filter_var($request->input('health_ride'), FILTER_VALIDATE_BOOLEAN) ? 'emergency' : 'ride'));
        $area = RideArea::trip($pickup_point->latitude, $pickup_point->longitude, $destination_point->latitude, $destination_point->longitude, auth('api')->user(), $service);
        if (isset($area['problem'])) {
            // Kept: where people want E-Ride and do not find it.
            \App\Lib\AfterAnswer::run(fn() => DemandGaps::refused($area['problem']->getData(true), $pickup_point->latitude, $pickup_point->longitude, $service, (string)auth('api')->id()));
            return $area['problem'];
        }
        $zone = $this->zoneService->findOne($area['zone']['id']);
        // A scheduled ride: within the admin's limits (shortest notice, how far ahead).
        if ($request->type == RIDE_REQUEST && $request->ride_request_type == SCHEDULED && !$request->trip_request_id
            && ($problem = app(\Modules\TripManagement\Service\ScheduledRideService::class)->timeProblem($request['scheduled_at']))) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'schedule_time', 'message' => $problem]]), 403);
        }
        // Area pause or no-go area (danger reports): no trips to or from it, when the admin
        // made pauses block. A scheduled ride never is: both sides are alerted before it.
        if ($request->ride_request_type != SCHEDULED
            && ($paused = app(\Modules\ZoneManagement\Service\SafetyService::class)->tripProblem($pickup_point, $destination_point))) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'area_paused', 'message' => $paused]]), 403);
        }

        // E-Ride Move: booked on a move vehicle. E-Ride sets no price, only the deposit is charged.
        $isMove = $request->type == RIDE_REQUEST && app(\Modules\TripManagement\Service\MoveTripService::class)->isMoveCategory($request->vehicle_category_id);
        if ($isMove) {
            $problem = match (true) {
                !\Modules\TripManagement\Lib\MoveSettings::enabled() => translate('Moves are not available right now.'),
                $request->ride_request_type == SCHEDULED => translate('Moves can only be booked for now.'),
                (bool)$request['bid'] || (bool)$request->trip_request_id => translate('The price of a move is agreed with the driver.'),
                default => null,
            };
            if ($problem) {
                return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'move', 'message' => $problem]]), 403);
            }
            $request->merge([
                'bid' => 0, 'estimated_fare' => 0, 'actual_fare' => 0, 'extra_estimated_fare' => 0,
                'extra_fare_fee' => 0, 'extra_fare_amount' => 0, 'surge_multiplier' => 0,
                'payment_method' => $request->payment_method ?: 'cash',
            ]);
        }

        // Ways to pay: the admin may turn cash and the wallet off (Trip management >
        // Ways to pay). A move is paid to the driver directly, so it is left out.
        if (!$isMove && !$request->trip_request_id) {
            $method = $request->payment_method ?: 'cash';
            if (!\Modules\TripManagement\Lib\PaymentWays::allows($method)) {
                return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'payment_method', 'message' => \Modules\TripManagement\Lib\PaymentWays::refusal($method)]]), 403);
            }
            // The receiver pays a parcel on delivery, in cash.
            if ($request->type == PARCEL && $request->payer == RECEIVER && !\Modules\TripManagement\Lib\PaymentWays::cash()) {
                return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'payment_method', 'message' => translate('The receiver cannot pay on delivery. The sender pays in the app with Mobile Money.')]]), 403);
            }
        }

        // Emergency ride: an urgent ride to care. Normal fare, no surge, no bidding, now only, a few a day.
        $isHealth = $request->type == RIDE_REQUEST && !$request->trip_request_id && filter_var($request->input('health_ride'), FILTER_VALIDATE_BOOLEAN);
        if ($isHealth && ($problem = app(\Modules\TripManagement\Service\HealthRideService::class)->problem(auth('api')->id(), $isMove, $request->ride_request_type, (bool)$request['bid'], $request['scheduled_at']))) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'health_ride', 'message' => $problem]]), 403);
        }
        if ($request->trip_request_id && $request['bid'] && $save_trip?->is_health_ride) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'health_ride', 'message' => translate('An emergency ride uses the normal fare, so there is no bidding.')]]), 403);
        }

        // The price is E-Ride's own (FareQuote), whatever the phone sent.
        $serverFare = null;
        // Set here only when they are true, below: never taken from the phone.
        $request->merge(['drop_fare_id' => null, 'drop_fare_price' => null, 'is_health_ride' => 0]);
        if (!$isMove && ($problem = $request->trip_request_id ? $this->raisedFare($request, $save_trip, $serverFare) : $this->quotedFare($request, $isHealth, $serverFare))) {
            return $problem;
        }
        $extraFare = $isMove ? null : $this->checkZoneExtraFare($zone);
        $surgePrice = $isMove ? null : $this->surgePricingService->checkSurgePricing(zoneId: $zone->id, tripType: $request->type, vehicleCategoryId: $request->vehicle_category_id, scheduledAt: $request['scheduled_at']);
        if ($serverFare !== null) {
            // Worked out when the customer saw it: a surge starting or ending since then changes nothing.
            $estimatedFare = $actualFare = $serverFare;
            $riseRequestCount = 0;
            $returnFee = $request->type == PARCEL ? $request->return_fee : 0;
            $cancellationFee = $request->type == PARCEL ? $request->cancellation_fee : 0;
        } elseif (array_key_exists('bid', $request->all()) && $request['bid']) {
            $estimatedFare = $request['actual_fare'];
            $actualFare = $request['actual_fare'];
            $riseRequestCount = 1;
            $returnFee = $request->type == PARCEL ? $request->return_fee : 0;
            $cancellationFee = $request->type == PARCEL ? $request->cancellation_fee : 0;
        } elseif (!empty($extraFare) || !empty($surgePrice)) {
            $estimatedFare = $request['extra_estimated_fare'];
            $actualFare = $request['extra_estimated_fare'];
            $riseRequestCount = 0;
            $returnFee = $request->type == PARCEL ? $request->extra_return_fee : 0;
            $cancellationFee = $request->type == PARCEL ? $request->extra_cancellation_fee : 0;
        } else {
            $estimatedFare = $request['estimated_fare'];
            $actualFare = $request['estimated_fare'];
            $riseRequestCount = 0;
            $returnFee = $request->type == PARCEL ? $request->return_fee : 0;
            $cancellationFee = $request->type == PARCEL ? $request->cancellation_fee : 0;
        }
        if ($isHealth) {
            // The normal fare, never the surge or extra-fare price, whatever the app sent.
            $estimatedFare = $actualFare = $request['estimated_fare'];
            $riseRequestCount = 0;
            $request->merge(['extra_fare_fee' => 0, 'extra_fare_amount' => 0, 'surge_multiplier' => 0, 'is_health_ride' => 1]);
        }
        // Drop fare: decided here from the route, never taken from the app. A rider's own bid keeps its price.
        $dropFare = null;
        if ($request->type == RIDE_REQUEST && !$isMove && !$request->trip_request_id && empty($request['bid'])) {
            $stops = json_decode((string)$request->input('intermediate_coordinates'), true);
            $dropFare = app(\Modules\PlaceManagement\Service\DropFareService::class)->match(
                pickup: $pickup_point,
                destination: $destination_point,
                vehicleCategoryId: (string)$request->vehicle_category_id,
                at: $request->ride_request_type == SCHEDULED && $request['scheduled_at'] ? \Illuminate\Support\Carbon::parse($request['scheduled_at']) : null,
                hasStops: is_array($stops) && count($stops) > 0,
                scheduled: $request->ride_request_type == SCHEDULED,
            );
            if ($dropFare) {
                $estimatedFare = $actualFare = max((float)$dropFare->price, \Modules\TripManagement\Lib\DepositSettings::least($zone->id, $request->vehicle_category_id));
                $riseRequestCount = 0;
                $request->merge(['extra_fare_fee' => 0, 'extra_fare_amount' => 0, 'surge_multiplier' => 0,
                    'drop_fare_id' => $dropFare->id, 'drop_fare_price' => $dropFare->price]);
            }
        }
        // Who rides and how it is paid (ZonePayRules): decided here from the zone, never taken from the app.
        if (!$request->trip_request_id) {
            $payProblem = $this->applyPayRules($request, $zone->id, $isMove, $isHealth);
            if ($payProblem) {
                return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => $payProblem[0], 'message' => $payProblem[1]]]), 403);
            }
        }
        DB::beginTransaction();
        try {
            if ($request->trip_request_id) {
                $save_trip = $this->tripRequestService->findOneBy(criteria: ['id' => $request['trip_request_id']]);
                $attributes = [
                    'estimated_fare' => $estimatedFare,
                    'actual_fare' => $actualFare,
                    'rise_request_count' => $riseRequestCount,
                    'discount_id' => null,
                    'discount_amount' => null,
                ];
                $this->tripRequestService->updatedBy(criteria: ['id' => $save_trip->id], data: $attributes);
            } else {
                $customer_coordinates = json_decode($request['customer_coordinates'], true);
                $customer_point = new Point($customer_coordinates[0], $customer_coordinates[1]);
                $request->merge([
                    'customer_id' => auth('api')->id(),
                    'zone_id' => $zone->id,
                    'pickup_coordinates' => $pickup_point,
                    'destination_coordinates' => $destination_point,
                    'estimated_fare' => $estimatedFare,
                    'actual_fare' => $actualFare,
                    'return_fee' => $returnFee,
                    'cancellation_fee' => $cancellationFee,
                    'customer_request_coordinates' => $customer_point,
                    'rise_request_count' => $riseRequestCount,
                    'is_move' => $isMove,
                    'move_photos' => $isMove ? app(\Modules\TripManagement\Service\MoveTripService::class)->validPhotoNames($request->input('move_photos')) : null,
                    // The customer's voice note for the driver, recorded while booking.
                    'voice_note' => null, 'voice_note_seconds' => null, 'voice_note_text' => null,
                    ...app(\Modules\TripManagement\Service\TripVoiceNoteService::class)->attributes($request->input('voice_note'), auth('api')->id()),
                ]);
                $save_trip = $this->tripRequestService->createRideRequest(attributes: $request->all());
            }

            if ($request->bid || $dropFare) {
                // A bid or a drop price is the price: no automatic discount on top.
                $dropFare?->increment('uses');
                $final = $this->tripRequestService->findOneBy(criteria: ['id' => $save_trip->id], relations: ['driver.lastLocations', 'time', 'coordinate', 'fee', 'parcelRefund']);
            } else {
                $vat_percent = (double)get_cache('vat_percent') ?? 1;
                $estimatedAmount = $actualFare / (1 + ($vat_percent / 100));
                $discount = $this->getEstimatedDiscount(
                    user: $save_trip->customer,
                    zoneId: $save_trip->zone_id,
                    tripType: $save_trip->type,
                    vehicleCategoryId: $save_trip->vehicle_category_id,
                    estimatedAmount: $estimatedAmount);
                if ($discount['discount_amount'] != 0) {
                    $attributes = [
                        'discount_id' => $discount['discount_id'],
                        'discount_amount' => $discount['discount_amount'],
                    ];
                    $this->tripRequestService->updatedBy(criteria: ['id' => $save_trip->id], data: $attributes);
                }
                $final = $this->tripRequestService->findOneBy(criteria: ['id' => $save_trip->id], relations: ['driver.lastLocations', 'time', 'coordinate', 'fee', 'parcelRefund']);
            }
            DB::commit();

            $search_radius = $final->is_health_ride ? app(\Modules\TripManagement\Service\HealthRideService::class)->radiusKm() : SearchSettings::maxKm($final->zone_id);
            if ($request->trip_request_id) {
                // A better price: everybody is asked again, from the nearest.
                app(\Modules\TripManagement\Service\DriverSearch::class)->again($final);
            }
            if ($final->is_health_ride) {
                try {
                    \Modules\AdminModule\Entities\AdminNotification::create(['model' => 'trip_request', 'model_id' => $final->id, 'message' => 'Emergency ride requested, trip #' . $final->ref_id]);
                } catch (\Throwable $e) {
                    Log::info('Emergency ride admin notification not saved', ['trip' => $final->id, 'error' => $e->getMessage()]);
                }
            }
            $final->ride_request_type != 'scheduled' && ProcessPushNotifications::dispatch(radius: $search_radius, trip: $final, parcelWeight: $request->weight ?? null)->afterResponse();
            if ($final->ride_request_type == SCHEDULED && !$request->trip_request_id) {
                // Deposit at booking (the admin's choice), and a heads-up if E-Ride has paused the area for that time.
                app(\Modules\TripManagement\Service\TripDepositService::class)->openAtBooking($final);
                $final->unsetRelation('deposit');
                $scheduledRides = app(\Modules\TripManagement\Service\ScheduledRideService::class);
                // Drivers see it now and can accept it ahead of time (once paid, when the deposit is due at booking).
                $scheduledRides->offerNow($final);
                app()->terminating(fn() => $scheduledRides->safetyCheck($final->id));
            }
            $trip = new TripRequestResource($final);

        } catch (Exception $exception) {
            DB::rollBack();
            Log::error(message: 'Trip Request Store Failed', context: [
                'exception' => $exception->getMessage(),
            ]);

            return response()->json(responseFormatter(DEFAULT_FAIL_200), 403);
        }

        return response()->json(responseFormatter(TRIP_REQUEST_STORE_200, $trip));
    }

    /**
     * Puts E-Ride's own price for this booking on the request: from the estimate the customer
     * saw, or worked out now when that is over an hour old. The answer to give when the price
     * is not what the customer saw, or this vehicle does not run here; null when all is well.
     */
    private function quotedFare($request, bool $isHealth, ?float &$serverFare): ?JsonResponse
    {
        // Bidding switched off: the price is the price.
        if ($request['bid'] && !(get_cache('bid_on_fare') ?? 0)) {
            $request->merge(['bid' => 0]);
        }
        $me = (string)auth('api')->id();
        $quote = FareQuote::find($me, $request);
        $fresh = false;
        if (!$quote) {
            $ask = GetEstimatedFaresOrNotRequest::create('/', 'POST', [
                'pickup_coordinates' => $request['pickup_coordinates'], 'destination_coordinates' => $request['destination_coordinates'],
                'pickup_address' => $request->pickup_address, 'destination_address' => $request->destination_address,
                'intermediate_coordinates' => $request->input('intermediate_coordinates'), 'type' => $request->type,
                'ride_request_type' => $request->ride_request_type, 'scheduled_at' => $request->input('scheduled_at'),
                'health_ride' => $isHealth ? 1 : 0, 'parcel_category_id' => $request->parcel_category_id, 'parcel_weight' => $request->input('weight'),
            ]);
            $ask->headers->set('zoneId', (string)$request->input('zone_id'));
            $answer = $this->getEstimatedFare($ask);
            if ($answer->getStatusCode() !== 200) {
                return $answer;
            }
            $quote = FareQuote::find($me, $request);
            $fresh = true;
        }
        if (!$quote) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'vehicle_not_here_403',
                'message' => translate('This vehicle does not run here. Choose another one.'),
            ]), 403);
        }
        $extra = $quote['extra_fare_fee'] > 0 || $quote['surge_multiplier'] > 0;
        $price = $extra ? $quote['extra_estimated_fare'] : $quote['estimated_fare'];
        $seen = (float)($extra ? ($request->input('extra_estimated_fare') ?: $request['estimated_fare']) : $request['estimated_fare']);
        // Dearer than what the customer agreed to: they are asked again, never charged by surprise.
        if ($fresh && $price > $seen * 1.02 + 1) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'fare_changed_403',
                'message' => translate(key: 'The price is now {amount}. Check the new price, then book again.', replace: ['amount' => getCurrencyFormat($price)]),
            ]), 403);
        }
        $parcel = $request->type == PARCEL;
        $request->merge(collect($quote)->except(['distance', 'minutes', 'guessed'])->all());
        $request->merge([
            'estimated_fare' => $quote['estimated_fare'],
            'estimated_distance' => $quote['distance'],
            'estimated_time' => $quote['minutes'],
            'route_estimated' => $quote['guessed'],
            'return_fee' => $parcel ? ($extra ? $quote['extra_return_fee'] : $quote['return_fee']) : 0,
            'cancellation_fee' => $parcel ? ($extra ? $quote['extra_cancellation_fee'] : $quote['cancellation_fee']) : 0,
        ]);
        // A bid (when bidding is on) keeps the customer's own offer.
        $serverFare = $request['bid'] ? null : (float)$price;
        return null;
    }

    /** A new price on a trip still waiting: a bid when bidding is on, else only a higher price than before. */
    private function raisedFare($request, $trip, ?float &$serverFare): ?JsonResponse
    {
        if (!$request['bid']) {
            $serverFare = (float)$trip->estimated_fare;
            return null;
        }
        if (!(get_cache('bid_on_fare') ?? 0) && (float)$request['actual_fare'] < (float)$trip->estimated_fare) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'fare_too_low_403',
                'message' => translate('Offer at least the price of the ride.'),
            ]), 403);
        }
        return null;
    }

    /**
     * Puts on the request what the new ride carries: how many people ride (1 up to the
     * vehicle category's seats), a ride for someone else (their name and phone), and how it
     * is paid in this zone: upfront or after, at a fixed price or worked out at the end, and
     * E-Ride's booking fee. A ride for someone else is always upfront at the price shown.
     * Moves, parcels and emergency rides keep their own way. [error_code, message] or null.
     */
    private function applyPayRules($request, string $zoneId, bool $isMove, bool $isHealth): ?array
    {
        $isRide = $request->type == RIDE_REQUEST;
        $count = (int)($request->input('passenger_count') ?: 1);
        $max = $isRide ? \Modules\TripManagement\Lib\ZonePayRules::maxPassengers((string)$request->vehicle_category_id) : 1;
        if ($isRide && ($count < 1 || $count > $max)) {
            return ['passenger_count', translate('This vehicle takes up to {count} people. Choose a bigger one.', replace: ['count' => $max])];
        }
        $forSomeone = $isRide && filter_var($request->input('for_someone'), FILTER_VALIDATE_BOOLEAN);
        $riderName = $riderPhone = null;
        if ($forSomeone) {
            $rules = \Modules\TripManagement\Lib\ZonePayRules::forZone($zoneId);
            if (!$rules['someone_else'] || $isMove || $isHealth) {
                return ['for_someone', translate('Booking for someone else is not available for this ride.')];
            }
            $riderPhone = preg_replace('/[^0-9+]/', '', (string)$request->input('rider_phone'));
            $digits = strlen(preg_replace('/\D/', '', $riderPhone));
            if ($digits < 8 || $digits > 15) {
                return ['rider_phone', translate('Enter the phone number of the person riding.')];
            }
            $riderName = mb_substr(trim(strip_tags((string)$request->input('rider_name'))), 0, 120) ?: null;
        }
        $pay = ['pay_upfront' => false, 'fixed_fare' => false, 'booking_fee' => 0.0];
        if ($isRide && !$isMove && !$isHealth) {
            $pay = \Modules\TripManagement\Lib\ZonePayRules::forBooking($zoneId, $forSomeone);
        }
        // Paid upfront: by Mobile Money in the app, never cash at the end.
        if ($pay['pay_upfront'] && $request->payment_method === 'cash') {
            $request->merge(['payment_method' => null]);
        }
        $request->merge([
            'passenger_count' => $isRide ? $count : 1,
            'for_someone' => $forSomeone,
            'rider_name' => $riderName,
            'rider_phone' => $riderPhone,
        ] + $pay);
        return null;
    }

    /**
     * A booking this customer made in the last 90 seconds for the same thing:
     * same type, same pickup and drop-off (within about 30 m), same vehicle
     * category for a ride, same time for a scheduled ride, and still live
     * (waiting for a driver or already taken by one).
     */
    private function recentDuplicateBooking($request): ?\Modules\TripManagement\Entities\TripRequest
    {
        $pickup = json_decode((string)$request['pickup_coordinates'], true);
        $drop = json_decode((string)$request['destination_coordinates'], true);
        if (!is_array($pickup) || !is_array($drop) || count($pickup) < 2 || count($drop) < 2) {
            return null;
        }
        $scheduled = $request->ride_request_type == SCHEDULED;
        $candidates = \Modules\TripManagement\Entities\TripRequest::with(['driver.lastLocations', 'time', 'coordinate', 'fee', 'parcelRefund'])
            ->where('customer_id', auth('api')->id())
            ->where('type', $request->type)
            // Also when a driver took it in the meantime: the retry is still the
            // same booking, not a second parcel or ride sent out to drivers.
            ->whereIn('current_status', [PENDING, ACCEPTED, OUT_FOR_PICKUP, ONGOING])
            ->where('created_at', '>', now()->subSeconds(90))
            ->when($request->type == RIDE_REQUEST, fn($q) => $q->where('vehicle_category_id', $request->vehicle_category_id))
            ->latest()->limit(5)->get();
        $near = fn($point, array $c) => $point && abs($point->latitude - (float)$c[0]) < 0.0003 && abs($point->longitude - (float)$c[1]) < 0.0003;
        foreach ($candidates as $trip) {
            if (!$near($trip->coordinate?->pickup_coordinates, $pickup) || !$near($trip->coordinate?->destination_coordinates, $drop)) {
                continue;
            }
            if (($trip->ride_request_type == SCHEDULED) !== $scheduled) {
                continue;
            }
            if ($scheduled && abs(strtotime((string)$trip->scheduled_at) - strtotime((string)$request['scheduled_at'])) > 60) {
                continue;
            }
            return $trip;
        }
        return null;
    }

    public function getEstimatedFare(GetEstimatedFaresOrNotRequest $request): JsonResponse
    {
        if ($request->type == "ride_request" &&  $request->trip_request_id == null){
            if ($this->tripRequestService->hasIncompleteRegularRide(data: ['type' => RIDE_REQUEST, 'ride_request_type' => 'regular', 'customer_id' => auth('api')->id()])) {
                return response()->json(responseFormatter(INCOMPLETE_RIDE_403), 403);
            }
        }

        $user = auth('api')->user();
        $pickupCoordinates = json_decode($request->pickup_coordinates, true);
        $destinationCoordinates = json_decode($request->destination_coordinates, true);
        $pickupPoint = new Point($pickupCoordinates[0], $pickupCoordinates[1]);
        $destinationPoint = new Point($destinationCoordinates[0], $destinationCoordinates[1]);
        $intermediateCoordinates = [];
        if ($request->filled('intermediate_coordinates')) {
            $intermediateCoordinates = json_decode($request->intermediate_coordinates, true);
            $maximumIntermediatePoint = 2;
            if (count($intermediateCoordinates) > $maximumIntermediatePoint) {

                return response()->json(responseFormatter(MAXIMUM_INTERMEDIATE_POINTS_403), 403);
            }
        }

        // The area comes from the pickup, not from the zoneId header: that one may be another city's.
        $service = $request->type == PARCEL ? 'parcel' : ($request->input('service') === 'move' ? 'move'
            : (filter_var($request->input('health_ride'), FILTER_VALIDATE_BOOLEAN) ? 'emergency' : 'ride'));
        $area = RideArea::trip((float)$pickupCoordinates[0], (float)$pickupCoordinates[1], (float)$destinationCoordinates[0], (float)$destinationCoordinates[1], $user, $service);
        if (isset($area['problem'])) {
            // Kept: where people want E-Ride and do not find it.
            \App\Lib\AfterAnswer::run(fn() => DemandGaps::refused($area['problem']->getData(true), (float)$pickupCoordinates[0], (float)$pickupCoordinates[1], $service, (string)auth('api')->id()));
            return $area['problem'];
        }
        $zone = $this->zoneService->findOne($area['zone']['id']);
        // Area pause or no-go area (danger reports): no trips to or from it for now. Scheduled rides
        // are not blocked (alerted before the pickup instead).
        $isScheduled = $request->ride_request_type == SCHEDULED && $request->filled('scheduled_at');
        if ($isScheduled && $request->type == 'ride_request'
            && ($problem = app(\Modules\TripManagement\Service\ScheduledRideService::class)->timeProblem($request->input('scheduled_at')))) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'schedule_time', 'message' => $problem]]), 403);
        }
        if (!$isScheduled && ($paused = app(\Modules\ZoneManagement\Service\SafetyService::class)->tripProblem($pickupPoint, $destinationPoint))) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'area_paused', 'message' => $paused]]), 403);
        }
        // Pauses that only warn: the rider sees why before booking (on every fare).
        $safetyNotice = $isScheduled ? null : app(\Modules\ZoneManagement\Service\SafetyService::class)->tripNotice($pickupPoint, $destinationPoint);
        // Emergency ride: checked before the fares, so the rider learns at once if they cannot book one.
        $isHealth = $request->type == 'ride_request' && filter_var($request->input('health_ride'), FILTER_VALIDATE_BOOLEAN);
        if ($isHealth && ($problem = app(\Modules\TripManagement\Service\HealthRideService::class)->problem($user->id, $request->input('service') === 'move', $request->ride_request_type, false, $request->input('scheduled_at')))) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'health_ride', 'message' => $problem]]), 403);
        }

        if ($request->type == 'ride_request') {
            // E-Ride Move (service=move) lists only the move vehicles; rides never do.
            $isMove = $request->input('service') === 'move';
            if ($isMove && !\Modules\TripManagement\Lib\MoveSettings::enabled()) {
                return response()->json(responseFormatter(NO_ACTIVE_CATEGORY_IN_ZONE_404), 403);
            }
            $tripFare = $this->tripFareService->getBy(criteria: ['zone_id' => $zone->id], relations: ['vehicleCategory']);
            $tripFare = $tripFare->filter(function ($item) use ($isMove) {
                return $item->vehicleCategory !== null && $item->vehicleCategory->is_active != 0
                    && $item->vehicleCategory->isMove() === $isMove;
            })->values();
            $availableCategories = $tripFare->pluck('vehicleCategory.type')->unique()->toArray();
            if (empty($availableCategories)) {
                return response()->json(responseFormatter(NO_ACTIVE_CATEGORY_IN_ZONE_404), 403);
            }
        } else {
            $parcelWeights = $this->parcelWeightService->getBy(limit: 9999, offset: 1);
            $parcelCategoryId = $request->parcel_category_id;
            $parcelWeight = $parcelWeights->firstWhere(function($parcelWeight) use ($request) {
                return $request->parcel_weight >= $parcelWeight->min_weight && $request->parcel_weight <= $parcelWeight->max_weight;
            });
            if (!$parcelWeight) {
                return response()->json(responseFormatter(PARCEL_WEIGHT_400), 403);
            }
            $parcelWeightId = $parcelWeight->id;
            $relations = [
                'fares' => [
                    ['parcel_weight_id', '=', $parcelWeightId],
                    ['zone_id', '=', $zone->id],
                    ['parcel_category_id', '=', $parcelCategoryId],
                ],
                'zone' => []
            ];
            $whereHasRelations = [
                'fares' => [
                    'parcel_weight_id' => $parcelWeightId,
                    'zone_id' => $zone->id,
                    'parcel_category_id' => $parcelCategoryId,
                ]
            ];
            $tripFare = $this->parcelFareService->findOneBy(criteria: ['zone_id' => $zone->id], whereHasRelations: $whereHasRelations, relations: $relations);
        }

        $getRoutes = getRoutes(
            originCoordinates: $pickupCoordinates,
            destinationCoordinates: $destinationCoordinates,
            intermediateCoordinates: $intermediateCoordinates,
            drivingMode: $request->type == 'ride_request'
                ? collect($availableCategories)->flatMap(fn($type) => resolveDrivingMode($type))->unique()->values()->all()
                : ['TWO_WHEELER'],
        );

        if (array_key_exists('error', $getRoutes)) {
            return response()->json(responseFormatter(ROUTE_NOT_FOUND_404), 403);
        }

        $estimatedFare = $this->estimatedFare(
            tripRequest: $request->all(),
            routes: $getRoutes,
            zone_id: $zone->id,
            zone: $zone,
            tripFare: $tripFare,
            beforeCreate: true
        );
        // Drop fares: a fixed price on popular routes, for each vehicle category that has one.
        if ($request->type == 'ride_request') {
            $estimatedFare = app(\Modules\PlaceManagement\Service\DropFareService::class)
                ->applyToEstimate(collect($estimatedFare), $pickupPoint, $destinationPoint, !empty($intermediateCoordinates),
                    $isScheduled ? \Illuminate\Support\Carbon::parse($request->input('scheduled_at')) : null, $isScheduled);
        }
        if ($isHealth) {
            $estimatedFare = app(\Modules\TripManagement\Service\HealthRideService::class)->applyToEstimate(collect($estimatedFare));
        }
        // The deposit is the least a ride costs: no price below it is shown, booked or offered to drivers.
        if ($request->type == 'ride_request') {
            $estimatedFare = \Modules\TripManagement\Lib\DepositSettings::floor($estimatedFare);
        }
        if ($safetyNotice) {
            $estimatedFare = collect($estimatedFare)->map(fn($entry) => array_merge((array)$entry, ['safety_notice' => $safetyNotice]))->values();
        }

        if (!($request->type == 'ride_request' && $request->input('service') === 'move')) {
            FareQuote::keep((string)$user->id, $request, $estimatedFare, (bool)($getRoutes[0]['estimated'] ?? false));
        }

        $recentAddressData = [
            'user_id' => $user?->id,
            'zone_id' => $zone->id,
            'pickup_lng' => $pickupCoordinates[0],
            'pickup_lat' => $pickupCoordinates[1],
            'destination_lng' => $destinationCoordinates[0],
            'destination_lat' => $destinationCoordinates[1],
            'pickup_address' => $request->pickup_address,
            'destination_address' => $request->destination_address,
        ];

        $recentAddressService = $this->recentAddressService;

        app()->terminating(function () use ($recentAddressService, $recentAddressData) {
            try {
                $recentAddressService->create(data: [
                    'user_id' => $recentAddressData['user_id'],
                    'zone_id' => $recentAddressData['zone_id'],
                    'pickup_coordinates' => DB::raw("ST_GeomFromText('POINT({$recentAddressData['pickup_lng']} {$recentAddressData['pickup_lat']})', 4326)"),
                    'destination_coordinates' => DB::raw("ST_GeomFromText('POINT({$recentAddressData['destination_lng']} {$recentAddressData['destination_lat']})', 4326)"),
                    'pickup_address' => $recentAddressData['pickup_address'],
                    'destination_address' => $recentAddressData['destination_address'],
                ]);
            } catch (\Throwable $e) {
                Log::warning('Recent address create failed', ['error' => $e->getMessage()]);
            }
        });

        return response()->json(responseFormatter(DEFAULT_200, $estimatedFare), 200);
    }

    public function rideList(RideListRequest $request): JsonResponse
    {
        if (!is_null($request->filter) && $request->filter != CUSTOM_DATE) {
            $date = getDateRange($request->filter);
        } elseif (!is_null($request->filter)) {
            $date = getDateRange([
                'start' => $request->start,
                'end' => $request->end
            ]);
        }

        $criteria = ['customer_id' => auth('api')->id()];
        $whereBetweenCriteria = [];
        if (!empty($date)) {
            $whereBetweenCriteria = ['created_at' => [$date['start'], $date['end']]];
        }

        if (!is_null($request->status) && $request->status != ALL) {
            $criteria['current_status'] = [$request->status];
        }
        $relations = ['driver', 'vehicle.model', 'vehicleCategory', 'time', 'coordinate', 'fee', 'parcel.parcelCategory', 'parcelRefund'];
        $data = $this->tripRequestService->getWithAvg(
            criteria: $criteria,
            relations: $relations,
            orderBy: ['ref_id' => 'desc'],
            limit: $request['limit'],
            offset: $request['offset'],
            withAvgRelation: ['driverReceivedReviews', 'rating'],
            whereBetweenCriteria: $whereBetweenCriteria
        );
        $resource = TripRequestResource::setData('distance_wise_fare')::collection($data);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $resource, limit: $request['limit'], offset: $request['offset']));
    }

    public function rideDetails($trip_request_id): JsonResponse
    {
        $criteria = ['id' => $trip_request_id];
        $relations = ['driver', 'vehicle.model', 'vehicle.brand', 'vehicleCategory', 'tripStatus',
            'coordinate', 'fee', 'time', 'parcel', 'parcelUserInfo', 'parcelRefund'];
        $withAvgRelation = ['driverReceivedReviews', 'rating'];

        $data = $this->tripRequestService->findOneWithAvg(criteria: $criteria, relations: $relations, withAvgRelation: $withAvgRelation);
        if (!$data) {
            return response()->json(responseFormatter(DEFAULT_404), 403);
        }
        $resource = TripRequestResource::make($data->append('distance_wise_fare'));
        return response()->json(responseFormatter(DEFAULT_200, $resource));
    }

    public function biddingList($trip_request_id, Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric',
            'offset' => 'required|numeric',
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $tripRequest = $this->tripRequestService->findOneBy(criteria: ['id' => $trip_request_id]);
        if ($tripRequest->current_status == PENDING) {
            $bidding = $this->fareBiddingService->getWithAvg(
                criteria: ['trip_request_id' => $trip_request_id, 'is_ignored' => 0],
                relations: ['driver_last_location', 'driver', 'trip_request', 'driver.vehicle.model'],
                limit: $request['limit'],
                offset: $request['offset'],
                withAvgRelation: ['driverReceivedReviews', 'rating']
            );
            $bidding = FareBiddingResource::collection($bidding);

            return response()->json(responseFormatter(constant: DEFAULT_200, content: $bidding, limit: $request['limit'], offset: $request['offset']));
        }
        return response()->json(responseFormatter(constant: DEFAULT_200, content: []));
    }


    /** Cars on the map around a point: the nearest ones heard of within the hour (else the others), never more than 40. */
    public function driversNearMe(Request $request): JsonResponse
    {
        if (!is_numeric($request->latitude) || !is_numeric($request->longitude)) {
            return response()->json(responseFormatter(constant: DEFAULT_200, content: []));
        }
        $zone = Cities::zoneAt($request->latitude, $request->longitude);
        $drivers = $this->tripRequestService->allNearestDrivers(
            latitude: $request->latitude,
            longitude: $request->longitude,
            zoneId: $zone['id'] ?? null,
            radius: SearchSettings::maxKm($zone['id'] ?? null)
        );
        $lately = $drivers->filter(fn($d) => $d->updated_at?->gt(now()->subMinutes(SearchSettings::RECENT_MINUTES)));
        return response()->json(responseFormatter(constant: DEFAULT_200, content: LastLocationResource::collection(($lately->isNotEmpty() ? $lately : $drivers)->take(40)->values())));
    }

    public function finalFareCalculation(Request $request): JsonResponse
    {
        $trip = $this->tripRequestService->findOne(
            id: $request['trip_request_id'],
            relations: ['vehicleCategory.tripFares', 'customer', 'driver', 'coupon', 'discount', 'time', 'coordinate', 'fee', 'tripStatus', 'parcelRefund']
        );
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if ($trip->current_status != 'completed' && $trip->current_status != 'cancelled' && $trip->type == 'ride_request') {
            return response()->json(responseFormatter(constant: TRIP_STATUS_NOT_COMPLETED_200));
        }
        if ($trip->customer_id != auth('api')->id() && $trip->driver_id != auth('api')->id()) {
            return response()->json(responseFormatter(constant: DEFAULT_404), 403);
        }
        // E-Ride Move: the price is settled in person; nothing is owed in the app.
        if ($trip->is_move) {
            if ($trip->current_status == COMPLETED || ($trip->current_status == CANCELLED && $trip->tripStatus?->ongoing)) {
                app(\Modules\TripManagement\Service\MoveTripService::class)->settle($trip);
                $trip->refresh();
            }
            return response()->json(responseFormatter(constant: DEFAULT_200, content: new TripRequestResource($trip->append('distance_wise_fare'))));
        }
        if (($trip->discount_amount != null && $trip->discount_amount > 0 && $trip->actual_fare == $trip->discount_amount) || $trip->paid_fare != 0) {
            // Paid upfront: settled from what was paid, if not yet (safe to repeat).
            if (app(\Modules\TripManagement\Service\TripDepositService::class)->settleCovered($trip)) {
                $trip->refresh();
            }
            $tripData = new TripRequestResource($trip->append('distance_wise_fare'));
            return response()->json(responseFormatter(constant: DEFAULT_200, content: $tripData));
        }
        if ($trip->type == 'ride_request') {
            $fare = $trip->vehicleCategory->tripFares->where('zone_id', $trip->zone_id)->first();
            if (!$fare) {
                return response()->json(responseFormatter(ZONE_404), 403);
            }
        } else {
            $fare = null;
        }
        DB::beginTransaction();
        $calculated_data = $this->calculateFinalFare($trip, $fare);
        $attributes = [
            'extra_fare_amount' => round($calculated_data['extra_fare_amount'], 2),
            'paid_fare' => round($calculated_data['final_fare'], 2),
            'actual_fare' => round($calculated_data['actual_fare'], 2),
            'actual_distance' => $calculated_data['actual_distance'],
        ];
        $this->tripRequestService->update(id: $request->trip_request_id, data: $attributes);
        $trip->refresh();
        $bidOnFare = $this->fareBiddingService->findOneBy(criteria: ['trip_request_id' => $trip->trip_request_id, 'is_ignored' => 0]);
        $response = $this->getFinalCouponDiscount(user: $trip->customer, trip: $trip);
        if ($response['discount'] != 0) {
            $admin_trip_commission = \Modules\TripManagement\Lib\TripCommission::forTrip($trip);
            $vat_percent = (double)get_cache('vat_percent') ?? 1;
            $final_fare_without_tax = ($trip->paid_fare - $trip->fee->vat_tax - $trip->fee->tips) - $response['discount'];
            $vat = ($vat_percent * $final_fare_without_tax) / 100;
            $admin_commission = (($final_fare_without_tax * $admin_trip_commission) / 100) + $vat;
            $attributes = [
                'coupon_id' => $response['coupon_id'],
                'coupon_amount' => $response['discount'],
                'paid_fare' => $final_fare_without_tax + $vat + $trip->fee->tips,
            ];
            $trip->fee()->update([
                'vat_tax' => $vat,
                'admin_commission' => $admin_commission
            ]);
            $this->tripRequestService->update(id: $trip->id, data: $attributes);
            $trip->refresh();
            $this->updateCouponCount($response['coupon'], $response['discount']);
        }
        // A drop price or a fixed price (the price shown when booking) keeps the discount given at booking.
        $dropPrice = $trip->type == 'ride_request' && (app(\Modules\PlaceManagement\Service\DropFareService::class)->holdsAtEnd($trip)
            || ($trip->fixed_fare && $trip->current_status == COMPLETED));
        if (!(($bidOnFare || $trip->rise_request_count > 0 || $dropPrice) && $trip->type == 'ride_request')) {
            $attributes = [
                'discount_id' => null,
                'discount_amount' => null,
            ];
            $this->tripRequestService->update(id: $trip->id, data: $attributes);
            $trip->refresh();
            $response = $this->getFinalDiscount(user: $trip->customer, trip: $trip);
            if ($response['discount_amount'] != 0) {
                $admin_trip_commission = \Modules\TripManagement\Lib\TripCommission::forTrip($trip);
                $vat_percent = (double)get_cache('vat_percent') ?? 1;
                $final_fare_without_tax = ($trip->paid_fare - $trip->fee->vat_tax - $trip->fee->tips) - $response['discount_amount'];
                $vat = ($vat_percent * $final_fare_without_tax) / 100;
                $admin_commission = (($final_fare_without_tax * $admin_trip_commission) / 100) + $vat;
                $finalAttributes = [
                    'discount_id' => $response['discount_id'],
                    'discount_amount' => $response['discount_amount'],
                    'paid_fare' => $final_fare_without_tax + $vat + $trip->fee->tips,
                ];
                $trip->fee()->update([
                    'vat_tax' => $vat,
                    'admin_commission' => $admin_commission
                ]);
                $this->tripRequestService->update(id: $trip->id, data: $finalAttributes);
                $trip->refresh();
                if ($response['discount_id'] != null) {
                    $this->updateDiscountCount($response['discount_id'], $response['discount_amount']);
                }
            }
        }
        DB::commit();
        // Paid upfront: the payment covers the fare, so the trip is settled now. The customer
        // (or the person they booked for) is never asked to pay again, and the driver sees it paid.
        if (app(\Modules\TripManagement\Service\TripDepositService::class)->settleCovered($trip)) {
            $trip->refresh();
        }
        $amount = $trip->paid_fare + $trip->return_fee;
        if ($trip->type == PARCEL && $trip->current_status == RETURNING && $trip?->parcel?->payer == "receiver") {
            $this->tripRequestService->update(id: $trip->id, data: [
                'paid_fare' => $amount,
                'due_amount' => $amount
            ]);
            $trip->refresh();
        }
        if ($trip->customer->referralCustomerDetails && $trip->customer->referralCustomerDetails->is_used == 0) {
            $trip->customer->referralCustomerDetails()->update([
                'is_used' => 1
            ]);
            if ($trip->customer?->referralCustomerDetails?->ref_by_earning_amount && $trip->customer?->referralCustomerDetails?->ref_by_earning_amount > 0) {
                $shareReferralUser = $trip->customer?->referralCustomerDetails?->shareRefferalCustomer;
                $this->customerReferralEarningTransaction($shareReferralUser, $trip->customer?->referralCustomerDetails?->ref_by_earning_amount);

                $push = getNotification('referral_reward_received');
                sendDeviceNotification(fcm_token: $shareReferralUser?->fcm_token,
                    title: translate(key: $push['title'], locale: $shareReferralUser?->current_language_key),
                    description: textVariableDataFormat(value: $push['description'], referralRewardAmount: getCurrencyFormat($trip->customer?->referralCustomerDetails?->ref_by_earning_amount), locale: $shareReferralUser?->current_language_key),
                    status: $push['status'],
                    ride_request_id: $shareReferralUser?->id,
                    notification_type: 'referral_code',
                    action: $push['action'],
                    user_id: $shareReferralUser?->id
                );
            }
        }
        $trip = new TripRequestResource($trip->append('distance_wise_fare'));

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $trip));
    }


    public function requestAction(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'driver_id' => 'required',
            'action' => 'required|in:accepted,rejected',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $trip = $this->tripRequestService->findOneBy(['id' => $request->trip_request_id], relations: ['coordinate']);
        $driver = $this->userService->findOneBy(criteria: ['id' => $request->driver_id], relations: ['vehicle', 'driverDetails', 'lastLocations']);
        if (!$trip || $trip->customer_id != auth('api')->id()) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if (!$driver || !$driver->driverDetails) {
            return response()->json(responseFormatter(constant: DRIVER_403), 403);
        }
        // Tapped twice: the first tap already gave the trip to this driver.
        if ($trip->driver_id && $trip->driver_id == $driver->id) {
            return response()->json(responseFormatter(BIDDING_ACTION_200));
        }
        if ($request['action'] == ACCEPTED && ($trip->driver_id || $trip->current_status !== PENDING)) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'trip_not_pending_403',
                'message' => translate('This trip already has a driver or has ended.'),
            ]), 403);
        }
        $user_status = $driver->driverDetails->availability_status;
        if ($user_status != 'on_bidding' && $user_status != 'available') {
            return response()->json(responseFormatter(constant: DRIVER_403), 403);
        }
        // The driver may have taken another customer since the offer.
        if ($request['action'] == ACCEPTED && $trip->type == RIDE_REQUEST && $trip->ride_request_type != SCHEDULED
            && \Modules\TripManagement\Entities\TripRequest::where('driver_id', $driver->id)
                ->where('type', RIDE_REQUEST)->where('ride_request_type', '!=', SCHEDULED)
                ->whereIn('current_status', [ACCEPTED, OUT_FOR_PICKUP])->exists()) {
            return response()->json(responseFormatter(constant: [
                'response_code' => 'driver_busy_403',
                'message' => translate('This driver has just taken another trip. Choose another offer.'),
            ]), 403);
        }
        if (!$driver->vehicle) {
            return response()->json(responseFormatter(constant: DEFAULT_404), 403);
        }
        if (get_cache('bid_on_fare') ?? 0) {
            $checkBid = $this->fareBiddingService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id, 'driver_id' => $request->driver_id]);

            if (!$checkBid) {
                return response()->json(responseFormatter(constant: DRIVER_BID_NOT_FOUND_403), 403);
            }

        }
        $env = env('APP_MODE');
        $otp = $env != "live" ? '0000' : rand(1000, 9999);

        $attributes = [
            'driver_id' => $driver->id,
            'otp' => $otp,
            'vehicle_id' => $driver->vehicle->id,
            'current_status' => OUT_FOR_PICKUP,
            'vehicle_category_id' => $driver->vehicle->category_id,
        ];

        if ($request['action'] == ACCEPTED) {
            if (get_cache('bid_on_fare') ?? 0) {
                $tripBidding = $this->fareBiddingService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id, 'is_ignored' => 0, 'driver_id' => $request->driver_id]);
                if (isset($tripBidding)) {
                    $attributes['actual_fare'] = $tripBidding->bid_fare;
                    $attributes['estimated_fare'] = $tripBidding->bid_fare;
                }
            }

            $driver_arrival_time = getRoutes(
                originCoordinates: [
                    $trip->coordinate->pickup_coordinates->latitude,
                    $trip->coordinate->pickup_coordinates->longitude
                ],
                destinationCoordinates: [
                    $driver->lastLocations->latitude,
                    $driver->lastLocations->longitude
                ],
                drivingMode: resolveDrivingMode($trip?->vehicleCategory?->type)
            );
            if (array_key_exists('error', $driver_arrival_time)) {
                return response()->json(responseFormatter(ROUTE_NOT_FOUND_404), 403);
            }
            if ($trip->type == 'ride_request') {
                $attributes['driver_arrival_time'] = (double)($driver_arrival_time[0]['duration']) / 60;
            }
            DB::beginTransaction();
            try {
                // Read again under the row lock: a driver may have accepted it directly,
                // or the trip ended, while the route was being asked for.
                $locked = $this->tripRequestService->getLockedTrip(data: ['id' => $trip->id]);
                if (!$locked || $locked->driver_id || $locked->current_status !== PENDING) {
                    DB::rollBack();
                    return response()->json(responseFormatter(constant: [
                        'response_code' => 'trip_not_pending_403',
                        'message' => translate('This trip already has a driver or has ended.'),
                    ]), 403);
                }
                $this->tripRequestService->update(id: $trip->id, data: $attributes);
                $trip->refresh();
                $this->tripRequestService->update(id: $trip->id, data: ['discount_id' => null, 'discount_amount' => null]);
                $trip->tripStatus()->update([$attributes['current_status'] => now()]);
                $trip->time()->update(['driver_arrival_time' => $attributes['driver_arrival_time'] ?? null]);
                DB::commit();
            } catch (\Throwable $e) {
                DB::rollBack();
                throw $e;
            }
            Cache::put($trip->id, ACCEPTED, now()->addHour());
            $this->rejectedDriverRequestService->deleteBy(criteria: ['trip_request_id' => $trip->id]);
            // Only now that the trip is this driver's: the others stop waiting for it.
            $data = $this->tempTripNotificationService->getBy(criteria: ['trip_request_id' => $request->trip_request_id, ['user_id', '!=', $driver->id]], relations: ['user']);
            if ($data->isNotEmpty()) {
                $push = getNotification('another_driver_assigned');
                $notification = [
                    'title' => $push['title'],
                    'description' => $push['description'],
                    'status' => $push['status'],
                    'ride_request_id' => $trip->id,
                    'type' => $trip->type,
                    'notification_type' => 'trip',
                    'action' => $push['action'],
                    'replace' => ['tripId' => $trip->ref_id],
                ];
                // Once the answer has left, and not to the driver who was chosen.
                \App\Lib\AfterAnswer::tell($notification, collect($data)->filter(fn($d) => (string)$d->user_id !== (string)$driver->id)->values(),
                    \App\Events\AnotherDriverTripAcceptedEvent::class, $trip);
            }
            $this->tempTripNotificationService->deleteBy(criteria: ['trip_request_id' => $trip->id]);
            if (get_cache('bid_on_fare') ?? 0) {
                // The other offers are gone with the trip taken.
                \Modules\TripManagement\Entities\FareBidding::where('trip_request_id', $trip->id)
                    ->where('driver_id', '!=', $driver->id)->delete();
            }
            app(TripDepositService::class)->open($trip->refresh());
            // The driver hears of a pause or a fresh danger report at the pickup or destination.
            $tripId = $trip->id;
            app()->terminating(fn() => app(\Modules\TripManagement\Service\ScheduledRideService::class)->safetyCheck($tripId, null, ['driver']));
            $push = getNotification('bid_accepted');
            sendDeviceNotification(fcm_token: $driver->fcm_token,
                title: translate(key: $push['title'], locale: $driver?->current_language_key),
                description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, approximateAmount: getCurrencyFormat($trip->estimated_fare), pickUpLocation: $trip->coordinate->pickup_address, locale: $driver?->current_language_key),
                status: $push['status'],
                ride_request_id: $trip->id,
                type: $trip->type,
                notification_type: 'trip',
                action: $push['action'],
                user_id: $driver->id);
            $this->tripRequestService->sendDriverIdentityVerificationPush($trip);
        } else {
            if (get_cache('bid_on_fare') ?? 0) {
                $all_bidding = $this->fareBiddingService->getBy(criteria: ['trip_request_id' => $request['trip_request_id']]);

                if (count($all_bidding) > 0) {
                    $this->fareBiddingService->deleteBy(criteria: ['trip_request_id' => $request['trip_request_id']]);
                }

            }
        }
        return response()->json(responseFormatter(constant: BIDDING_ACTION_200));
    }


    public function rideResumeStatus(): JsonResponse
    {
        $criteria = ['ride_request_type' => 'regular'];
        $trip = $this->tripRequestService->getIncompleteRide(criteria: $criteria);
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        $trip = TripRequestResource::make($trip);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $trip));
    }

    public function pendingParcelList(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric',
            'offset' => 'required|numeric',
        ]);

        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $data = $this->tripRequestService->getPendingParcel(data: array_merge($validator->validated(), ['user_column' => 'customer_id']));
        $trips = TripRequestResource::collection($data);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $trips, limit: $request->limit, offset: $request->offset));
    }

    public function rideStatusUpdate($trip_request_id, Request $request): JsonResponse
    {
        $this->tripRequestService->normalizeBracketedInput($request, 'identity_mismatch_reason');

        $validator = Validator::make($request->all(), [
            'status' => 'required',
            'identity_mismatch_reason' => 'sometimes|array',
            'identity_mismatch_reason.*' => 'in:' . implode(',', array_keys(IDENTITY_MISMATCH_REASONS)),
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $trip = $this->tripRequestService->findOne(id: $trip_request_id, relations: ['driver', 'driver.lastLocations', 'time', 'coordinate', 'fee', 'parcelRefund']);

        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        $response = match (true) {
            $trip->current_status === CANCELLED => TRIP_STATUS_CANCELLED_403,
            $trip->current_status === COMPLETED => TRIP_STATUS_COMPLETED_403,
            $trip->current_status === RETURNING => TRIP_STATUS_RETURNING_403,
            $trip->is_paused => TRIP_REQUEST_PAUSED_404,
            default => null,
        };

        if ($response) {
            return response()->json(responseFormatter(constant: $response), 403);
        }

        // A Food & Shops delivery is cancelled from its order, not the trip:
        // the trip is prepaid and the store is already cooking.
        if ($request->status == 'cancelled' && \Modules\StoreManagement\Entities\StoreOrder::where('trip_request_id', $trip->id)->exists()) {
            return response()->json(responseFormatter(constant: DEFAULT_403, errors: [[
                'error_code' => 'store_order',
                'message' => translate('This delivery belongs to a food or shop order. Contact support if there is a problem with it.'),
            ]]), 403);
        }

        $identityMismatch = $this->tripRequestService->resolveIdentityMismatch($trip, $request->status, $request['identity_mismatch_reason'] ?? null);
        $statusBeforeUpdate = $trip->current_status;

        $attributes = [
            'trip_status' => $request['status'],
            'trip_cancellation_reason' => $identityMismatch['cancel_reason'] ?? $request['cancel_reason'] ?? null,
            'is_identity_mismatched' => $identityMismatch['is_identity_mismatched'] ? 1 : 0,
        ];

        $parcelReturnTimeFeeStatus = businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false;
        $time = (int)businessConfig('return_time_for_driver', PARCEL_SETTINGS)?->value;
        $timeType = businessConfig('return_time_type_for_driver', PARCEL_SETTINGS)?->value;

        if ($parcelReturnTimeFeeStatus) {
            if ($timeType === 'hour') {
                $returnTime = Carbon::now()->addHours($time)->second(0);
            } else {
                $returnTime = Carbon::now()->addDays($time)->second(0);
            }
        } else {
            $returnTime = Carbon::now();
        }

        if ($request->status == 'cancelled' && (in_array($trip->current_status, [OUT_FOR_PICKUP, PENDING, ACCEPTED]))) {
            //referral
            if ($trip->customer->referralCustomerDetails && $trip->customer->referralCustomerDetails->is_used == 0) {
                $trip->customer->referralCustomerDetails()->update([
                    'is_used' => 1
                ]);
                if ($trip->customer?->referralCustomerDetails?->ref_by_earning_amount && $trip->customer?->referralCustomerDetails?->ref_by_earning_amount > 0) {
                    $shareReferralUser = $trip->customer?->referralCustomerDetails?->shareRefferalCustomer;
                    $this->customerReferralEarningTransaction($shareReferralUser, $trip->customer?->referralCustomerDetails?->ref_by_earning_amount);

                    $push = getNotification('referral_reward_received');
                    sendDeviceNotification(fcm_token: $shareReferralUser?->fcm_token,
                        title: translate(key: $push['title'], locale: $shareReferralUser?->current_language_key),
                        description: textVariableDataFormat(value: $push['description'], referralRewardAmount: getCurrencyFormat($trip->customer?->referralCustomerDetails?->ref_by_earning_amount), locale: $shareReferralUser?->current_language_key),
                        status: $push['status'],
                        ride_request_id: $shareReferralUser?->id,
                        notification_type: 'referral_code',
                        action: $push['action'],
                        user_id: $shareReferralUser?->id
                    );
                }
            }

            $data = $this->tempTripNotificationService->getBy(criteria: [
                'trip_request_id' => $trip_request_id
            ], relations: ['user']);

            // The assigned driver hears of it even when nobody else was offered the trip.
            if ($trip->driver_id || $data->isNotEmpty()) {
                $push = $trip->ride_request_type == SCHEDULED ? getNotification('customer_canceled_the_trip') : getNotification('customer_canceled_trip');
                if ($trip->driver_id)
                {
                    if (!is_null($trip->driver->fcm_token)) {
                        sendDeviceNotification(fcm_token: $trip->driver->fcm_token,
                            title: translate(key: $push['title'], locale: $trip?->driver?->current_language_key),
                            description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, sentTime: pushSentTime($trip->updated_at), locale: $trip?->driver?->current_language_key),
                            status: $push['status'],
                            ride_request_id: $trip->id,
                            type: $trip->type,
                            notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                            action: $push['action'],
                            user_id: $trip->driver->id
                        );
                    }
                    try {
                        checkReverbConnection() && CustomerTripCancelledEvent::broadcast($trip->driver, $trip);
                    } catch (\Exception $exception) {
                    }
                    $this->driverDetailService->updateAvailability(data: ['user_id' => $trip->driver_id, 'trip_type' => $trip->type == PARCEL ? PARCEL : ($trip->ride_request_type == SCHEDULED ? SCHEDULED : RIDE_REQUEST)]);
                    $attributes['driver_id'] = $trip->driver_id;
                } else
                {
                    $notification = [
                        'title' => translate($push['title']),
                        'description' => translate($push['description']),
                        'status' => $push['status'],
                        'ride_request_id' => $trip->id,
                        'type' => $trip->type,
                        'notification_type' => 'trip',
                        'action' => $push['action'],
                        'replace' => ['tripId' => $trip->ref_id, 'sentTime' => pushSentTime($trip->updated_at)],
                    ];
                    // Once the answer has left: nobody waits for thirty phones to ring.
                    \App\Lib\AfterAnswer::tell($notification, $data, CustomerTripCancelledEvent::class, $trip);
                }
                $this->tempTripNotificationService->deleteBy(criteria: ['trip_request_id' => $trip->id]);
            }
        }


        if ($trip->driver_id && ($request->status == 'completed' || $request->status == 'cancelled') && $trip->current_status == ONGOING) {
            if ($request->status == 'cancelled') {
                $attributes['fee']['cancelled_by'] = 'customer';
            }
            $attributes['coordinate']['drop_coordinates'] = tripDropPoint($trip, $request->status == 'completed');
            $drivingMode = resolveDrivingMode($trip?->vehicleCategory?->type);
            $intermediate_coordinate = [];
            if ($trip->coordinate->is_reached_1) {
                if ($trip->coordinate->is_reached_2) {
                    $intermediate_coordinate[1] = [
                        $trip->coordinate->int_coordinate_2->latitude,
                        $trip->coordinate->int_coordinate_2->longitude
                    ];
                }
                $intermediate_coordinate[0] = [
                    $trip->coordinate->int_coordinate_1->latitude,
                    $trip->coordinate->int_coordinate_1->longitude
                ];
                ksort($intermediate_coordinate); // first stop first
            }
            $getRoutes = getRoutes([
                $trip->coordinate->pickup_coordinates->latitude,
                $trip->coordinate->pickup_coordinates->longitude
            ], [$attributes['coordinate']['drop_coordinates']->latitude, $attributes['coordinate']['drop_coordinates']->longitude], $intermediate_coordinate, $drivingMode);
            if (array_key_exists('error', $getRoutes)) {
                return response()->json(responseFormatter(constant: [ 'response_code' => 'drop_off_location_not_found_404',
                    'message' => translate('Drop off location not found')]), 403);
            }
            $this->driverDetailService->updateAvailability(data: ['user_id' => $trip->driver_id, 'trip_type' => $trip->type == PARCEL ? PARCEL : ($trip->ride_request_type == SCHEDULED ? SCHEDULED : RIDE_REQUEST)]);
            $tripType = $trip->type == PARCEL ? PARCEL : ($trip->ride_request_type == SCHEDULED ? 'schedule_ride' : 'trip');
            if ($request->status == 'cancelled' && $trip->type == PARCEL) {
                $push = getNotification(key: $tripType . '_canceled', group: ($parcelReturnTimeFeeStatus ? 'driver' : 'customer'));
                if (!is_null($trip->driver->fcm_token)) {
                    sendDeviceNotification(fcm_token: $trip->driver->fcm_token,
                        title: translate(key: $push['title'], locale: $trip?->driver?->current_language_key),
                        description: textVariableDataFormat(value: $push['description'], parcelId: $trip->ref_id, sentTime: pushSentTime($trip->updated_at), dueTime: ($parcelReturnTimeFeeStatus ? $returnTime->format('d M, Y h:i a') : null), locale: $trip?->driver?->current_language_key),
                        status: $push['status'],
                        ride_request_id: $request['trip_request_id'],
                        type: $trip->type,
                        notification_type: 'parcel',
                        action: $push['action'],
                        user_id: $trip->driver->id
                    );
                }
            } else {
                $push = getNotification($tripType . '_completed');
                if (!is_null($trip->driver->fcm_token)) {
                    sendDeviceNotification(fcm_token: $trip->driver->fcm_token,
                        title: translate(key: $push['title'], locale: $trip?->driver?->current_language_key),
                        description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, parcelId: $trip->ref_id, sentTime: pushSentTime($trip->updated_at), locale: $trip?->driver?->current_language_key),
                        status: $push['status'],
                        ride_request_id: $request['trip_request_id'],
                        type: $trip->type,
                        notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                        action: $push['action'],
                        user_id: $trip->driver->id
                    );
                }
            }

            try {
                checkReverbConnection() && CustomerTripCancelledAfterOngoingEvent::broadcast($trip);
            } catch (\Exception $exception) {
            }
        }
        try
        {
            DB::beginTransaction();
            if ($attributes['fee'] ?? null) {
                $trip->fee()->update($attributes['fee']);
            }
            if ($attributes['trip_status'] ?? null) {
                $this->tripRequestService->update(id: $trip->id, data: ['current_status' => $attributes['trip_status']]);
                $trip->tripStatus()->update([$attributes['trip_status'] => now()]);
                if ($attributes['trip_status'] == COMPLETED || $attributes['trip_status'] == CANCELLED) {
                    $trip?->tripNavigation()->delete();
                }
            }
            if ($attributes['trip_cancellation_reason'] ?? null) {
                $this->tripRequestService->update(id: $trip->id, data: ['trip_cancellation_reason' => $attributes['trip_cancellation_reason']]);
            }
            if ($attributes['is_identity_mismatched'] ?? null) {
                $this->tripRequestService->update(id: $trip->id, data: ['is_identity_mismatched' => 1]);
            }
            if ($attributes['driver_id'] ?? null) {
                $this->tripRequestService->update(id: $trip->id, data: ['driver_id' => null]);
            }
            if ($attributes['coordinate'] ?? null) {
                $coordinate = $trip->coordinate;
                if ($coordinate) {
                    $coordinate->update([
                        'drop_coordinates' => $attributes['coordinate']['drop_coordinates'],
                    ]);
                }
            }
            if (($request->status == 'cancelled' || $request->status == 'completed') && $trip->driver_id && $trip->current_status == ONGOING) {
                $this->customerLevelUpdateChecker(auth()->user());
                $this->driverLevelUpdateChecker($trip->driver);
            }


            if ($trip->driver_id && $request->status == 'cancelled' && $trip->current_status == ONGOING && $trip->type == PARCEL) {
                $env = env('APP_MODE');
                $otp = $env != "live" ? '0000' : rand(1000, 9999);
                $returningAttributes = [];
                $returningAttributes['otp'] = $otp;
                if ($trip?->parcel?->payer == SENDER) {
                    $returningAttributes['paid_fare'] = ($trip->paid_fare + $trip->return_fee);
                    $returningAttributes['due_amount'] = $trip->return_fee;
                    $returningAttributes['payment_status'] = PARTIAL_PAID;
                }
                $returningAttributes['current_status'] = RETURNING;
                $returningAttributes['return_time'] = $returnTime;
                $this->tripRequestService->update(id: $trip->id, data: $returningAttributes);
                $trip->refresh();
                $trip->tripStatus()->update([
                    RETURNING => now()
                ]);
                if (businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) {
                    $trip->lateReturnPenaltyNotification()->create([
                        'sending_notification_at' => $trip->return_time
                    ]);
                }
            }

            DB::commit();

        } catch (Exception $exception)
        {
            DB::rollBack();
            Log::error(message: 'Ride status update error', context: [
                'exception' => $exception->getMessage(),
                'trip_request_id' => $trip_request_id,
                'attributes' => $attributes
            ]);
            return response()->json(responseFormatter(constant: DEFAULT_FAIL_200), 403);
        }

        if ($attributes['is_identity_mismatched'] ?? null) {
            $this->tripRequestService->sendIdentityMismatchCancellationPush($trip, $request['identity_mismatch_reason'] ?? []);
        }
        if ($request->status == CANCELLED) {
            // A wrong driver or vehicle is never the customer's fault.
            app(TripDepositService::class)->onTripCancelled($trip->id, 'customer', $statusBeforeUpdate, forceFree: (bool)($attributes['is_identity_mismatched'] ?? false));
            $trip->unsetRelation('deposit');
        }
        if ($trip->is_move && $statusBeforeUpdate == ONGOING && in_array($request->status, [COMPLETED, CANCELLED])) {
            app(\Modules\TripManagement\Service\MoveTripService::class)->settle($trip);
            $trip->refresh();
            $trip->unsetRelation('deposit');
        }

        return response()->json(responseFormatter(DEFAULT_UPDATE_200, TripRequestResource::make($trip)));
    }

    public function ignoreBidding(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'bidding_id' => 'required',
        ]);
        if ($validator->fails()) {

            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $bidding = $this->fareBiddingService->findOneBy(criteria: ['id' => $request->bidding_id]);
        if (!$bidding) {

            return response()->json(responseFormatter(constant: DRIVER_BID_NOT_FOUND_403), 403);
        }

        $this->fareBiddingService->update(id: $request->bidding_id, data: ['is_ignored' => 1]);
        if ($bidding->driver_id) {
            if (!is_null($bidding->driver->fcm_token)) {
                $push = getNotification('customer_rejected_bid');
                sendDeviceNotification(fcm_token: $bidding->driver->fcm_token,
                    title: translate(key: $push['title'], locale: $bidding->driver->current_language_key),
                    description: textVariableDataFormat(value: $push['description'], tripId: $bidding->trip_request->ref_id, approximateAmount: getCurrencyFormat($bidding->bid_fare), locale:  $bidding->driver->current_language_key),
                    status: $push['status'],
                    ride_request_id: $bidding->trip_request_id,
                    type: $bidding->trip_request_id,
                    notification_type: 'trip',
                    action: $push['action'],
                    user_id: $bidding->driver->id
                );
            }
        }

        return response()->json(responseFormatter(constant: DEFAULT_200));
    }

    public function arrivalTime(Request $request): JsonResponse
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
        $this->tripRequestTimeService->update(id: $time->id, data: ['customer_arrives_at' => now()]);

        return response()->json(responseFormatter(constant: DEFAULT_UPDATE_200));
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

        $this->tripRequestService->update(id: $request->trip_request_id, data: [
            'map_screenshot' => $request->file,
        ],);

        return response()->json(responseFormatter(DEFAULT_200));
    }

    public function unpaidParcelRequest(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'limit' => 'required|numeric',
            'offset' => 'required|numeric',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $relations = ['customer', 'driver', 'vehicleCategory', 'vehicleCategory.tripFares', 'vehicle', 'coupon', 'time',
            'coordinate', 'fee', 'tripStatus', 'zone', 'vehicle.model', 'fare_biddings', 'parcel', 'parcelUserInfo', 'parcelRefund'];

        $criteria = [
            'customer_id' => auth('api')->id(),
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

    public function coordinateArrival(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
            'is_reached' => 'required|in:coordinate_1,coordinate_2,destination',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $trip = $this->tripRequestCoordinateService->findOneBy(criteria: ['trip_request_id' => $request->trip_request_id]);
        $data = match ($request->is_reached) {
            'coordinate_1' => ['is_reached_1' => true],
            'coordinate_2' => ['is_reached_2' => true],
            'destination' => ['is_reached_destination' => true],
        };
        $this->tripRequestCoordinateService->update(id: $trip->id, data: $data);

        return response()->json(responseFormatter(DEFAULT_UPDATE_200));

    }

    public function receivedReturningParcel($trip_request_id): JsonResponse
    {
        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $trip_request_id], relations: ['driver', 'driver.driverDetails', 'driver.lastLocations', 'time', 'coordinate', 'fee', 'parcelRefund', 'parcel']);
        if (!$trip) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if ($trip->current_status == RETURNED) {
            return response()->json(responseFormatter(TRIP_STATUS_RETURNED_403), 403);
        }
        // Only the customer's own parcel: a food order goes back to the store,
        // which confirms with the return code, not the person who ordered.
        if ($trip->customer_id != auth('api')->id() || \Modules\StoreManagement\Entities\StoreOrder::where('trip_request_id', $trip->id)->exists()) {
            return response()->json(responseFormatter(DEFAULT_403), 403);
        }
        DB::beginTransaction();
        $attributes = [];

        if (($trip?->fee?->cancelled_by == CUSTOMER || (businessConfig('do_not_charge_customer_return_fee')?->value ?? 0) == 0 && businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) && $trip?->parcel?->payer == 'sender' && $trip->due_amount > 0) {
            $this->cashReturnFeeTransaction($trip);
        }
        if (($trip?->fee?->cancelled_by == CUSTOMER || (businessConfig('do_not_charge_customer_return_fee')?->value ?? 0) == 0 && businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) && $trip?->parcel?->payer == 'receiver' && $trip->due_amount > 0) {
            $this->cashTransaction($trip, true);
            $this->cashReturnFeeTransaction($trip);
        }
        if ($trip?->fee?->cancelled_by == CUSTOMER) {
            $attributes['payment_status'] = PAID;
        }
        $attributes['due_amount'] = 0;
        $attributes['current_status'] = RETURNED;
        $this->tripRequestService->update(id: $trip->id, data: $attributes);
        $trip->refresh();
        $trip->tripStatus()->update([
            RETURNED => now()
        ]);
        $trip->lateReturnPenaltyNotification()->delete();
        DB::commit();
        $this->returnTimeExceedFeeTransaction($trip);
        $driverDetails = $this->driverDetailService->findOneBy(criteria: ['user_id' => $trip->driver_id]);
        $this->driverDetailService->updatedBy(criteria: ['user_id' => $trip->driver_id], data: ['parcel_count' => max(0, $driverDetails->parcel_count - 1)]);
        $push = getNotification('parcel_returned');
        sendDeviceNotification(fcm_token: $trip->driver->fcm_token,
            title: translate(key: $push['title'], locale: $trip->driver->current_language_key),
            description: textVariableDataFormat(value: $push['description'], parcelId: $trip->ref_id, customerName: $trip->customer->first_name, locale: $trip->driver->current_language_key),
            status: $push['status'],
            ride_request_id: $trip_request_id,
            type: $trip->type,
            notification_type: 'parcel',
            action: $push['action'],
            user_id: $trip->driver->id
        );

        return response()->json(responseFormatter(DEFAULT_UPDATE_200, TripRequestResource::make($trip)));
    }

    public function editScheduledTrip(Request $request, $trip_request_id): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'scheduled_at' => 'required',
        ]);

        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }

        $trip = $this->tripRequestService->findOneBy(criteria: ['id' => $trip_request_id]);

        // Only the rider's own scheduled ride, while no driver has taken it.
        if (!$trip || $trip->customer_id !== auth('api')->id() || $trip->ride_request_type == 'regular' || $trip->current_status !== PENDING) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        if ($problem = app(\Modules\TripManagement\Service\ScheduledRideService::class)->timeProblem($request->scheduled_at)) {
            return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => 'schedule_time', 'message' => $problem]]), 403);
        }


        $driverRequestNotifyTime = businessConfig(key: 'driver_request_notify_time', settingsType: SCHEDULE_TRIP_SETTINGS)->value ?? 0;
        $driverRequestNotifyTimeType = businessConfig(key: 'driver_request_notify_time_type', settingsType: SCHEDULE_TRIP_SETTINGS)->value ?? 'minute';
        $scheduled_at = Carbon::parse($request->scheduled_at)->format('Y-m-d H:i:s');
        $scheduled_at = Carbon::createFromFormat('Y-m-d H:i:s', $scheduled_at);
        $sending_notification_at = match ($driverRequestNotifyTimeType) {
            'hour' => $scheduled_at->copy()->subHours($driverRequestNotifyTime),
            'minute' => $scheduled_at->copy()->subMinutes($driverRequestNotifyTime),
            'day' => $scheduled_at->copy()->subDays($driverRequestNotifyTime),
            default => $scheduled_at,
        };
        $sending_notification_at = $sending_notification_at->format('Y-m-d H:i:s');

        $criteria = [
            'scheduled_at' => $request->scheduled_at,
            'sending_notification_at' => $sending_notification_at,
            // Drivers hear of it again at the new time, and the safety heads-up is checked again for it.
            'is_notification_sent' => 0,
            'schedule_marks' => null,
        ];

        $trip = $this->tripRequestService->update(id: $trip_request_id, data: $criteria);
        // Drivers see the new time now.
        app(\Modules\TripManagement\Service\ScheduledRideService::class)->offerNow(\Modules\TripManagement\Entities\TripRequest::find($trip_request_id));
        $resource = TripRequestResource::make($trip->append('distance_wise_fare'));

        return response()->json(responseFormatter(DEFAULT_UPDATE_200, $resource));
    }

    public function pendingRideList(Request $request) {
        $user = $this->userService->findOneBy(criteria: ['id' => auth('api')->id()]);
        $criteria = [
            'type' => RIDE_REQUEST,
            'customer_id' => $user->id,
        ];
        $relations = ['driver', 'vehicle.model', 'vehicleCategory', 'tripStatus',
            'coordinate', 'fee', 'time',];
        $trips = $this->tripRequestService->getCustomerPendingRideList(criteria: $criteria, relations: $relations, limit: $request->limit, offset: $request->offset);

        $transformedTrips = TripRequestResource::collection($trips);

        return response()->json(
            responseFormatter(
                constant: DEFAULT_200,
                content: $transformedTrips,
                limit: $request['limit'],
                offset: $request['offset'],
            )
        );
    }
}
