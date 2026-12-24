<?php

namespace App\Console\Commands;

use App\Events\CustomerTripCancelledEvent;
use App\Events\DriverTripCancelledEvent;
use Illuminate\Console\Command;
use Modules\TripManagement\Entities\TempTripNotification;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Service\DemandGaps;
use Modules\TripManagement\Service\TripDepositService;

class CancelPendingTrips extends Command
{
    protected $signature = 'trip-request:cancel';
    protected $description = 'Auto Cancel Pending Trip after certain period';

    public function __construct()
    {
        parent::__construct();
    }

    public function handle()
    {
        $activeMinutes = now()->subMinutes(get_cache('trip_request_active_time') ?? 10);
        $reverbConnected = checkReverbConnection();

        TripRequest::with(['customer', 'tempNotifications.user', 'coordinate'])
            ->whereIn('current_status', [PENDING])
            ->whereNull('scheduled_at')
            ->where('updated_at', '<', $activeMinutes)
            ->chunkById(100, function ($trips) use ($reverbConnected, $activeMinutes) {
                foreach ($trips as $trip) {
                    // Cancel first, and only if it is still waiting: a driver may have
                    // accepted it a moment ago. Nobody is told about a trip that goes on.
                    $cancelled = TripRequest::whereKey($trip->id)
                        ->where('current_status', PENDING)->whereNull('driver_id')
                        ->where('updated_at', '<', $activeMinutes)
                        ->update(['current_status' => CANCELLED]);
                    if (!$cancelled) {
                        continue;
                    }
                    $trip->tripStatus()->update([CANCELLED => now()]);
                    // A deposit paid before the first driver cancelled, and no other was found: it is
                    // given back, and its own message says so.
                    $moneyBack = app(TripDepositService::class)->onTripCancelled($trip->id, 'no_driver', PENDING)?->status === \Modules\TripManagement\Entities\TripDeposit::REFUNDED;
                    if ($at = $trip->coordinate?->pickup_coordinates) {
                        DemandGaps::note(DemandGaps::NO_DRIVER, $at->latitude, $at->longitude, $trip->is_move ? 'move' : ($trip->type == PARCEL ? 'parcel' : 'ride'), (string)$trip->customer_id, null, null, $trip);
                    }
                    $tripType = $trip->type == RIDE_REQUEST ? 'trip' : PARCEL;
                    $push = getNotification(key: $tripType . '_canceled', group: 'customer');
                    // A food or shop delivery: the order asks for another rider by itself
                    // (StoreOrderService::syncFromTrip). Its customer is not told "cancelled",
                    // only the drivers who were offered it.
                    $storeTrip = \Modules\StoreManagement\Entities\StoreOrder::where('trip_request_id', $trip->id)->exists();
                    $storeTrip || $moneyBack || sendDeviceNotification(fcm_token: $trip->customer->fcm_token,
                        title: translate(key: $trip->type == PARCEL ? 'No driver took your parcel' : 'No driver took your ride', locale: $trip->customer?->current_language_key),
                        description: translate(key: $trip->type == PARCEL ? 'You have not been charged. Please try again in a few minutes.' : 'You have not been charged. Ask again, or choose another vehicle.', locale: $trip->customer?->current_language_key),
                        status: 1,
                        ride_request_id: $trip->id,
                        type: $trip->type,
                        notification_type: $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                        action: $push['action'],
                        user_id: $trip->customer->id
                    );
                    $reverbConnected && !$storeTrip && DriverTripCancelledEvent::broadcast($trip, null, 'no_driver');
                    if ($trip->tempNotifications->isNotEmpty()) {
                        $notification = [
                            'title' => $push['title'],
                            'description' => $push['description'],
                            'status' => $push['status'],
                            'ride_request_id' => $trip->id,
                            'type' => $trip->type,
                            'notification_type' => $trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                            'action' => $push['action'],
                            'replace' => ['tripId' => $trip?->ref_id, 'sentTime' => pushSentTime($trip->updated_at)]
                        ];

                        foreach ($trip->tempNotifications as $tempNotification) {
                            if ($tempNotification?->user->is_active) {
                                sendDeviceNotification(
                                    fcm_token: $tempNotification->user?->fcm_token,
                                    title: translate(key: $notification['title'], locale: $tempNotification->user?->current_language_key),
                                    description: translate(key: $notification['description'], replace: $notification['replace'], locale: $tempNotification->user?->current_language_key),
                                    status: $notification['status'],
                                    image: $notification['image'] ?? null,
                                    ride_request_id: $notification['ride_request_id'] ?? null,
                                    type: $notification['type'] ?? null,
                                    notification_type: $notification['notification_type'] ?? null,
                                    action: $notification['action'] ?? null,
                                    user_id: $tempNotification->user->id ?? null,
                                );
                            }

                            $reverbConnected && CustomerTripCancelledEvent::broadcast($tempNotification->user, $trip);
                        }

                        TempTripNotification::where('trip_request_id', $trip->id)->delete();
                    }
                }
            });
    }
}
