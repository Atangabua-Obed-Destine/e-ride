<?php

namespace App\Jobs;

use App\Events\CustomerTripRequestEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\TripManagement\Entities\TempTripNotification;
use Modules\TripManagement\Lib\SearchSettings;
use Modules\TripManagement\Lib\TripReservation;
use Modules\TripManagement\Service\DriverSearch;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;

class ProcessPushNotifications implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $radius;
    protected $trip;
    protected $parcelWeight;
    protected $exceptDriverId;
    /** A second round for the same request: drivers already rung are left alone. */
    protected $skipNotified;
    public function __construct( $radius, $trip, $parcelWeight = null, $exceptDriverId = null, $skipNotified = false)
    {
        $this->radius = $radius;
        $this->trip = $trip;
        $this->parcelWeight = $parcelWeight;
        $this->exceptDriverId = $exceptDriverId;
        $this->skipNotified = $skipNotified;
    }


    public function handle(): void
    {
        try {
            $tripRequestService = app()->make(TripRequestServiceInterface::class);

            // Everybody who could take it, up to $km away.
            $near = fn(float $km) => $tripRequestService->findNearestDrivers(
                latitude: $this->trip->coordinate->pickup_coordinates->latitude,
                longitude: $this->trip->coordinate->pickup_coordinates->longitude,
                zoneId: (string)$this->trip->zone_id,
                radius: $km,
                vehicleCategoryId: $this->trip->vehicle_category_id,
                requestType: $this->trip->type,
                rideRequestType: $this->trip->ride_request_type,
                parcelWeight: $this->parcelWeight,
                femaleDriverOnly: (bool)($this->trip->is_female_driver_requested ?? false),
                scheduledAt: $this->trip->scheduled_at
            );
            $max = min((float)$this->radius ?: 15, 60);
            // Held for the riders a shop chose: they are looked for everywhere near. Else this
            // round's drivers, the nearest first (Service\DriverSearch).
            $find_drivers = TripReservation::active($this->trip)
                ? $near(max($max, SearchSettings::maxKm($this->trip->zone_id)))
                : app(DriverSearch::class)->next($this->trip, $max, $near, $this->exceptDriverId);

            if (count($find_drivers) === 0) {
                return;
            }
            $reverbConnected = checkReverbConnection();

            // A store's delivery held for the riders it chose: only they are rung.
            // "My riders first" opens to everyone at once when none of them is near.
            if (TripReservation::active($this->trip)) {
                $chosen = collect($find_drivers)->filter(fn($d) => in_array((string)$d?->user?->id, (array)$this->trip->reserved_for, true))->values();
                if ($chosen->isNotEmpty()) {
                    $find_drivers = $chosen;
                } elseif ($this->trip->reserved_until !== null) {
                    \Modules\TripManagement\Entities\TripRequest::whereKey($this->trip->id)->update(['reserved_for' => null, 'reserved_until' => null]);
                    $this->trip->reserved_for = null;
                    $this->trip->reserved_until = null;
                    $find_drivers = app(DriverSearch::class)->next($this->trip, $max, $near, $this->exceptDriverId);
                } else {
                    return;
                }
            }
            $alreadyRung = $this->skipNotified
                ? TempTripNotification::where('trip_request_id', $this->trip->id)->pluck('user_id')->map(fn($id) => (string)$id)->all()
                : [];

            $requestType = $this->trip->type == PARCEL ? 'parcel_request' : (
            $this->trip->ride_request_type == SCHEDULED ? 'schedule_trip_request' : 'ride_request'
            );
            $push = getNotification('new_' . $requestType);
            if ($this->trip->is_move) {
                // Same action (every driver app rings for it), move wording, no fare.
                $push['title'] = 'New move request';
                $push['description'] = 'A customer needs a truck from {pickUpLocation}. You agree the price together at the pickup.';
            } elseif ($this->trip->is_health_ride) {
                // Urgent, to care: the driver app shows it in red. Not an ambulance.
                $push['title'] = 'Emergency ride request';
                $push['description'] = 'Urgent: a rider needs to get to {dropOffLocation} for care. Pickup at {pickUpLocation}.';
            }
            $notification = [
                'title' => $push['title'],
                'description' => $push['description'],
                'status' => $push['status'],
                'ride_request_id' => $this->trip->id,
                'type' => $this->trip->type,
                'notification_type' => $this->trip->type == RIDE_REQUEST ? 'trip' : 'parcel',
                'action' => $push['action'],
                'replace' => [
                    'tripId' => $this->trip->ref_id,
                    'parcelId' => $this->trip->parcel_id,
                    'approximateAmount' => getCurrencyFormat($this->trip->estimated_fare),
                    'dropOffLocation' => $this->trip->coordinate->destination_address,
                    'pickUpLocation' => $this->trip->coordinate->pickup_address,
                ],
            ];

            $tempNotificationRows = [];
            $deviceNotifications = [];

            foreach ($find_drivers as $data) {
                if ($this->exceptDriverId && $data?->user?->id == $this->exceptDriverId) {
                    continue;
                }
                if ($alreadyRung && in_array((string)$data?->user?->id, $alreadyRung, true)) {
                    continue;
                }
                try {
                    if ($data?->user?->fcm_token && $data?->user?->is_active) {
                        $tempNotificationRows[] = [
                            'user_id' => $data->user->id,
                            'trip_request_id' => $this->trip->id,
                        ];
                        $deviceNotifications[] = [
                            'fcm_token' => $data->user->fcm_token,
                            'title' => translate(key: $notification['title'], locale: $data->user?->current_language_key),
                            'description' => translate(key: $notification['description'], replace: $notification['replace'], locale: $data->user?->current_language_key),
                            'status' => $notification['status'],
                            'image' => $notification['image'] ?? null,
                            'ride_request_id' => $notification['ride_request_id'] ?? null,
                            'type' => $notification['type'] ?? null,
                            'notification_type' => $notification['notification_type'] ?? null,
                            'action' => $notification['action'] ?? null,
                            'user_id' => $data->user->id ?? null,
                            // Shown on the driver's ringing request alert.
                            'notificationData' => [
                                'pickup_address' => (string)($notification['replace']['pickUpLocation'] ?? ''),
                                'estimated_fare' => $this->trip->is_move ? '' : (string)($notification['replace']['approximateAmount'] ?? ''),
                                'is_move' => $this->trip->is_move ? '1' : '0',
                                'is_health_ride' => $this->trip->is_health_ride ? '1' : '0',
                                // One line under the address, in the driver's language: what kind of trip.
                                'tags' => implode('  ·  ', array_filter([
                                    $this->trip->is_health_ride ? translate(key: 'Emergency ride', locale: $data->user?->current_language_key) : null,
                                    $this->trip->is_move ? translate(key: 'Move', locale: $data->user?->current_language_key) : null,
                                    (int)$this->trip->passenger_count > 1 ? translate(key: '{count} people', replace: ['count' => (int)$this->trip->passenger_count], locale: $data->user?->current_language_key) : null,
                                    $this->trip->for_someone ? translate(key: 'For someone else', locale: $data->user?->current_language_key) : null,
                                    $this->trip->pay_upfront ? translate(key: 'Paid in the app', locale: $data->user?->current_language_key) : null,
                                ])),
                            ],
                        ];
                    }
                    $data?->user && $reverbConnected && CustomerTripRequestEvent::broadcast($data->user, $this->trip);
                } catch (\Throwable $e) {
                    \Log::warning('ProcessPushNotifications: per-driver notify failed', [
                        'trip_id'   => $this->trip->id,
                        'driver_id' => $data?->user?->id,
                        'error'     => $e->getMessage(),
                    ]);
                }
            }

            if (!empty($tempNotificationRows)) {
                try {
                    TempTripNotification::insert($tempNotificationRows);
                } catch (\Throwable $e) {
                    \Log::warning('ProcessPushNotifications: temp notification batch insert failed', [
                        'trip_id' => $this->trip->id,
                        'count' => count($tempNotificationRows),
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if (!empty($deviceNotifications)) {
                sendBatchDeviceNotification($deviceNotifications);
            }

            if (!$this->skipNotified && !is_null(businessConfig('server_key', NOTIFICATION_SETTINGS))) {
                try {
                    sendTopicNotification(
                        'admin_notification',
                        translate('new_request_notification'),
                        translate('new_request_has_been_placed'),
                        'null',
                        $this->trip->id,
                        $this->trip->type,
                    );
                } catch (\Throwable $e) {
                    \Log::warning('ProcessPushNotifications: admin topic notify failed', [
                        'trip_id' => $this->trip->id,
                        'error'   => $e->getMessage(),
                    ]);
                }
            }
        } catch (\Throwable $e) {
            \Log::error('ProcessPushNotifications: job failed', [
                'trip_id' => $this->trip->id ?? null,
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
        }
    }
}
