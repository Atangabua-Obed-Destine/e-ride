<?php

use Illuminate\Support\Facades\Route;
use Modules\TripManagement\Http\Controllers\Api\Customer\ParcelRefundController;
use Modules\TripManagement\Http\Controllers\Api\Customer\SafetyAlertController;
use Modules\TripManagement\Http\Controllers\Api\Customer\TripDepositController;
use Modules\TripManagement\Http\Controllers\Api\Customer\TripReportController;
use Modules\TripManagement\Http\Controllers\Api\Customer\TripRequestController as NewCustomerTripController;
use Modules\TripManagement\Http\Controllers\Api\Driver\TripRequestController as NewDriverTripController;
use Modules\TripManagement\Http\Controllers\Api\PaymentController;
use Modules\TripManagement\Http\Controllers\Api\Customer\MoveController as CustomerMoveController;
use Modules\TripManagement\Http\Controllers\Api\Driver\MoveController as DriverMoveController;
use Modules\TripManagement\Http\Controllers\Api\Customer\TripShareController;
use Modules\TripManagement\Http\Controllers\Api\Customer\TripCheckinController;
use Modules\TripManagement\Http\Controllers\Api\Customer\HealthRideController;
use Modules\TripManagement\Http\Controllers\Api\Customer\LostItemController as CustomerLostItemController;
use Modules\TripManagement\Http\Controllers\Api\Driver\LostItemController as DriverLostItemController;

/**
 * CUSTOMER API LIST
 */

#### NEW CUSTOMER TRIP CONTROLLER ####
Route::group(['prefix' => 'customer', 'middleware' => ['auth:api', 'maintenance_mode']], function () {
    Route::get('drivers-near-me', [NewCustomerTripController::class, 'driversNearMe']);
    Route::group(['prefix' => 'ride', 'middleware' => 'trip.owner:customer'], function () {
        Route::controller(NewCustomerTripController::class)->group(function () {
            Route::post('get-estimated-fare', 'getEstimatedFare')->middleware('throttle:estimates');
            Route::post('create', 'createRideRequest')->middleware('trip.lock:customer');
            Route::put('ignore-bidding', 'ignoreBidding');
            Route::get('bidding-list/{trip_request_id}', 'biddingList');
            Route::put('update-status/{trip_request_id}', 'rideStatusUpdate')->middleware('trip.lock');
            Route::get('details/{trip_request_id}', 'rideDetails')->middleware('trip.lock');
            Route::get('list', 'rideList');
            Route::get('final-fare', 'finalFareCalculation')->middleware('trip.lock');
            Route::post('trip-action', 'requestAction')->middleware('trip.lock');
            Route::get('ride-resume-status', 'rideResumeStatus');
            Route::put('arrival-time', 'arrivalTime');
            Route::put('coordinate-arrival', 'coordinateArrival');
            Route::get('ongoing-parcel-list', 'pendingParcelList');
            Route::get('unpaid-parcel-list', 'unpaidParcelRequest');
            Route::put('received-returning-parcel/{trip_request_id}', 'receivedReturningParcel')->middleware('trip.lock');

            // edit schedule trip
            Route::put('edit-scheduled-trip/{trip_request_id}', 'editScheduledTrip')->middleware('trip.lock');
            // pending ride list
            Route::get('pending-ride-list', 'pendingRideList');
        });
        Route::post('track-location', [NewDriverTripController::class, 'trackLocation']);
        // Share trip: the live link, and stop sharing.
        Route::post('{tripId}/share', [TripShareController::class, 'share'])->middleware('throttle:30,1,trip-share');
        Route::delete('{tripId}/share', [TripShareController::class, 'stop'])->middleware('throttle:10,1,trip-share-stop');
        Route::get('payment', [PaymentController::class, 'payment'])->middleware('trip.lock');
        Route::get('digital-payment', [PaymentController::class, 'digitalPayment'])->withoutMiddleware(['auth:api', 'trip.owner:customer'])->middleware('trip.lock');

        // Booking deposit, paid after a driver accepts.
        Route::get('deposit/{tripId}', [TripDepositController::class, 'show']);
        Route::post('deposit/{tripId}/wallet', [TripDepositController::class, 'payWithWallet'])->middleware('throttle:10,1,deposit-wallet');
        Route::put('deposit/{tripId}/money-back', [TripDepositController::class, 'moneyBackNumber'])->middleware('throttle:10,1,money-back');
        Route::post('deposit/{tripId}/ask-back', [TripDepositController::class, 'askBack'])->middleware('throttle:10,1,deposit-ask-back');
        Route::get('deposit/{tripId}/pay-url', [TripDepositController::class, 'payUrl'])->middleware('throttle:10,1,deposit-pay-url');
        Route::get('deposit-pay/{deposit}', [TripDepositController::class, 'pay'])
            ->name('trip-deposit.pay')
            ->withoutMiddleware('auth:api')
            ->middleware('signed:relative');
    });
    // E-Ride Move: the trip itself is booked through ride/create.
    Route::group(['prefix' => 'move'], function () {
        Route::post('photos', [CustomerMoveController::class, 'photos'])->middleware('throttle:20,1,move-photos');
        Route::get('directory', [CustomerMoveController::class, 'directory']);
        Route::post('directory/{listingId}/contact', [CustomerMoveController::class, 'contact'])->middleware('throttle:30,1,move-contact');
        Route::put('{tripId}/no-agreement', [CustomerMoveController::class, 'noAgreement']);
    });
    Route::group(['prefix' => 'trusted-contacts'], function () {
        Route::get('/', [TripShareController::class, 'contacts']);
        Route::post('/', [TripShareController::class, 'storeContact'])->middleware('throttle:20,1,trusted-contacts');
        Route::put('{contactId}', [TripShareController::class, 'updateContact'])->middleware('throttle:20,1,trusted-contacts');
        Route::delete('{contactId}', [TripShareController::class, 'destroyContact']);
        Route::post('{contactId}/night-share', [TripShareController::class, 'nightShare'])->middleware('throttle:20,1,trusted-contacts');
    });
    Route::get('trip-checkin', [TripCheckinController::class, 'show']);
    Route::post('trip-checkin/{checkinId}/answer', [TripCheckinController::class, 'answer'])->middleware('throttle:20,1,trip-checkin');
    Route::get('trip-report/reasons', [TripReportController::class, 'reasons']);
    Route::post('trip-report', [TripReportController::class, 'store'])->middleware('throttle:5,1,trip-report');
    // Health rides: care places near the rider and the numbers to call (booking goes through ride/create).
    Route::get('health-rides/places', [HealthRideController::class, 'places'])->middleware('throttle:20,1,health-places');
    // Lost and found
    Route::get('lost-items', [CustomerLostItemController::class, 'index']);
    Route::get('lost-items/{id}', [CustomerLostItemController::class, 'show']);
    Route::post('lost-items', [CustomerLostItemController::class, 'store'])->middleware('throttle:5,60,lost-item-report');
    Route::post('lost-items/{id}/action', [CustomerLostItemController::class, 'act'])->middleware('throttle:20,1,lost-item');
    Route::group(['prefix' => 'parcel'], function () {
        Route::controller(ParcelRefundController::class)->group(function () {
            Route::group(['prefix' => 'refund'], function () {
                Route::post('create', 'createParcelRefundRequest');
            });
        });
    });
    Route::group(['prefix' => 'safety-alert', 'middleware' => 'trip.owner:customer'], function () {
        Route::controller(SafetyAlertController::class)->group(function () {
            Route::post('store', 'storeSafetyAlert');
            Route::put('resend/{trip_request_id}', 'resendSafetyAlert');
            Route::put('mark-as-solved/{trip_request_id}', 'markAsSolvedSafetyAlert');
            Route::get('show/{trip_request_id}', 'showSafetyAlert');
            Route::delete('undo/{trip_request_id}', 'deleteSafetyAlert');
        });
    });
});


/**
 * DRIVER API LIST
 */
Route::group(['prefix' => 'driver', 'middleware' => ['auth:api', 'maintenance_mode']], function () {
    Route::get('last-ride-details', [NewDriverTripController::class, 'lastRideDetails']);
    Route::put('move/{tripId}/no-agreement', [DriverMoveController::class, 'noAgreement']);
    // Lost and found
    Route::get('lost-items', [DriverLostItemController::class, 'index']);
    Route::get('lost-items/{id}', [DriverLostItemController::class, 'show']);
    Route::post('lost-items/{id}/action', [DriverLostItemController::class, 'act'])->middleware('throttle:20,1,lost-item');
    Route::group(['prefix' => 'ride', 'middleware' => ['auth:api', 'maintenance_mode']], function () {
        Route::get('final-fare', [NewCustomerTripController::class, 'finalFareCalculation'])->middleware('trip.lock');
        Route::get('payment', [PaymentController::class, 'payment'])->middleware(['trip.owner:driver', 'trip.lock']);


        #### NEW DRIVER TRIP CONTROLLER ####
        Route::controller(NewDriverTripController::class)->group(function () {
            Route::get('show-ride-details', 'showRideDetails');
            Route::get('all-ride-list', 'allRideList');
            Route::put('ride-waiting', 'rideWaiting');
            Route::get('list', 'rideList');
            Route::put('arrival-time', 'arrivalTime')->middleware('trip.owner:driver');
            Route::put('coordinate-arrival', 'coordinateArrival')->middleware('trip.owner:driver');
            Route::get('ongoing-parcel-list', 'pendingParcelList');
            Route::get('unpaid-parcel-list', 'unpaidParcelRequest');
            Route::put('resend-otp', 'resendOtp')->middleware('trip.owner:driver');
            Route::post('match-otp', 'matchOtp')->middleware('trip.lock');
            Route::post('track-location', 'trackLocation');
            Route::get('details/{ride_request_id}', 'rideDetails')->middleware('trip.lock');
            Route::get('pending-ride-list', 'pendingRideList');
            Route::put('returned-parcel', 'returnedParcel')->middleware('trip.lock');
            Route::get('overview', 'tripOverview');
            Route::post('ignore-trip-notification', 'ignoreTripNotification');
            Route::put('update-status', 'rideStatusUpdate')->middleware('trip.lock');
            Route::post('trip-action', 'requestAction')->middleware('trip.lock:driver');
            Route::post('bid', 'bid')->middleware('trip.lock');
            Route::put('update-to-out-for-pickup/{tripId}', 'updateToOutForPickup')->middleware('trip.lock');
        });
    });
    Route::group(['prefix' => 'safety-alert', 'middleware' => 'trip.owner:driver'], function () {
        Route::controller(\Modules\TripManagement\Http\Controllers\Api\Driver\SafetyAlertController::class)->group(function () {
            Route::post('store', 'storeSafetyAlert');
            Route::put('resend/{trip_request_id}', 'resendSafetyAlert');
            Route::put('mark-as-solved/{trip_request_id}', 'markAsSolvedSafetyAlert');
            Route::get('show/{trip_request_id}', 'showSafetyAlert');
            Route::delete('undo/{trip_request_id}', 'deleteSafetyAlert');
        });
    });
});

Route::post('ride/store-screenshot', [NewDriverTripController::class, 'storeScreenshot'])->middleware(['auth:api', 'trip.owner']);
