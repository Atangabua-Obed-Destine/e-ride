<?php

namespace Modules\UserManagement\Http\Controllers\Api\User;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Modules\TripManagement\Service\Interfaces\TripNavigationServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;
use Modules\UserManagement\Service\Interfaces\UserLastLocationServiceInterface;
use Modules\UserManagement\Transformers\LastLocationResource;
use Modules\UserManagement\Service\LastPosition;

class LocationController extends Controller
{
    protected $userLastLocationService;
    protected $tripRequestService;
    protected $tripNavigationService;

    public function __construct(UserLastLocationServiceInterface $userLastLocationService, TripRequestServiceInterface $tripRequestService, TripNavigationServiceInterface $tripNavigationService)
    {
        $this->userLastLocationService = $userLastLocationService;
        $this->tripRequestService = $tripRequestService;
        $this->tripNavigationService = $tripNavigationService;
    }

    public function storeLastLocation(Request $request)
    {
        // One's own position only: the signed-in person, whatever user_id the app sends.
        // Nobody signed in: nothing to keep (a 401 here would sign older apps out).
        $me = auth('api')->user();
        if (!$me) {
            return response()->json(responseFormatter(constant: DEFAULT_200, content: ''));
        }
        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 400);
        }
        // The ride area is worked out here: the phone may still name the one it started in.
        $type = $me->user_type === DRIVER ? DRIVER : CUSTOMER;
        $userLastLocation = LastPosition::keep($me, $request->latitude, $request->longitude);
        $userLastLocation?->setRelation('user', $me);
        $attributes = ['latitude' => $request->latitude, 'longitude' => $request->longitude];
        $ongoingTrip = $userLastLocation?->user?->getDriverOngoingTrip();

        if ((businessConfig('enable_real_time_location_sharing', TRIP_SETTINGS)?->value ?? 0) && $type == DRIVER && $ongoingTrip) {
            DB::transaction(function () use ($userLastLocation, $attributes, $ongoingTrip) {
                    $tripNavigationId = $userLastLocation->user
                        ->getDriverOngoingTrip()
                        ?->tripNavigation
                        ?->id;

                    if ($tripNavigationId) {
                        $tripNavigation = $this->tripNavigationService->getLockedTrip(data: ['id' => $tripNavigationId]);
                        if (!$tripNavigation || !$tripNavigation->trip || !$tripNavigation->trip->coordinate) {
                            return;
                        }
                        $intermediateCoordinates =
                            $tripNavigation->trip->coordinate->intermediate_coordinates
                                ? json_decode($tripNavigation->trip->coordinate->intermediate_coordinates, true)
                                : [];

                        $destinationCoordinates = [
                            $tripNavigation->trip->coordinate->destination_coordinates->latitude,
                            $tripNavigation->trip->coordinate->destination_coordinates->longitude,
                        ];

                        $lat = (float) $attributes['latitude'];
                        $lng = (float) $attributes['longitude'];

                        $isDeviated = isDriverDeviated(
                            $tripNavigation->encoded_polyline,
                            $lat,
                            $lng
                        );


                        if (!$isDeviated) {
                            $newEncodedPolyline = slicePolylineFromVehiclePosition(
                                $tripNavigation->encoded_polyline,
                                $lat,
                                $lng
                            );

                            $tripNavigation->update([
                                'encoded_polyline' => $newEncodedPolyline
                            ]);

                            return response()->json(responseFormatter(constant: DEFAULT_200, content: ''));
                        }

                        // Off the route: the trip's shared live route (Google at most every 30 s).
                        $response = liveTripRoutes(
                            tripId: (string)$tripNavigation->trip->id,
                            leg: 'trip',
                            origin: [$lat, $lng],
                            destination: $destinationCoordinates,
                            intermediate: $intermediateCoordinates,
                            drivingMode: resolveDrivingMode($tripNavigation->trip->vehicleCategory?->type)
                        );

                        if (!array_key_exists('error', $response)) {
                            $tripNavigation->update([
                                'encoded_polyline' => $response[0]['encoded_polyline']
                            ]);
                        }
                    }
            });
        }

        return response()->json(responseFormatter(constant: DEFAULT_200, content: ''));
    }

    public function getLastLocation(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'trip_request_id' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(constant: DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $trip = $this->tripRequestService->findOne(id: $request['trip_request_id']);
        // Where a driver is: only for the customer and the driver of that trip.
        $me = auth('api')->id();
        if (!$trip || !$me || !in_array((string)$me, [(string)$trip->customer_id, (string)$trip->driver_id], true)) {
            return response()->json(responseFormatter(constant: TRIP_REQUEST_404), 403);
        }
        $userLastLocation = $this->userLastLocationService->findOneBy(criteria: ['user_id' => $trip->driver_id]);
        $latLocation = LastLocationResource::make($userLastLocation);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $latLocation));
    }
}
