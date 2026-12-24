<?php

namespace Modules\TripManagement\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\ParcelManagement\Transformers\InformationResource;
use Modules\ParcelManagement\Transformers\UserResource;
use Modules\PromotionManagement\Transformers\CouponResource;
use Modules\PromotionManagement\Transformers\DiscountResource;
use Modules\TripManagement\Entities\TripDeposit;
use Modules\TripManagement\Service\TripDepositService;
use Modules\UserManagement\Transformers\CustomerResource;
use Modules\UserManagement\Transformers\DriverResource;
use Modules\VehicleManagement\Transformers\VehicleModelResource;
use Modules\VehicleManagement\Transformers\VehicleCategoryResource;
use Modules\VehicleManagement\Transformers\VehicleResource;
use Modules\ZoneManagement\Transformers\ZoneResource;

class TripRequestResource extends JsonResource
{
    public static $key = false;

    /** paid_fare minus the part of the booking deposit that counts toward it. */
    protected function amountDueAfterDeposit(): float
    {
        $fare = (float)$this->paid_fare;
        $deposit = $this->deposit;
        $applied = match ($deposit?->status) {
            TripDeposit::PAID => min($deposit->amount, max(0, $fare)),
            TripDeposit::APPLIED => $deposit->applied_amount,
            default => 0,
        };
        return round(max(0, $fare - $applied), 2);
    }

    public static function setData($key)
    {
        self::$key = $key;
        return __CLASS__;
    }

    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray($request)
    {
        $fee = [];
        $trip_request = [
            'id' => $this->id,
            'ref_id' => $this->ref_id,
            'customer' => CustomerResource::make($this->whenLoaded('customer')),
            'driver' => DriverResource::make($this->whenLoaded('driver')),
            'vehicle_category' => VehicleCategoryResource::make($this->whenLoaded('vehicleCategory')),
            'vehicle' => VehicleResource::make($this->whenLoaded('vehicle')),
            'zone' => ZoneResource::make($this->whenLoaded('zone')),
            'model' => VehicleModelResource::make($this->whenLoaded('vehicle.model')),
            'estimated_fare' => round((double)$this->estimated_fare, 2),
            'actual_fare' => $this->actual_fare,
            'return_fee' => $this->return_fee,
            'return_time' => $this->return_time,
            'due_amount' => $this->due_amount,
            'discount_actual_fare' => $this->discount_actual_fare,
            'estimated_distance' => $this->estimated_distance,
            'paid_fare' => round((double)$this->paid_fare, 2),
            'actual_distance' => round((double)$this->actual_distance, 2),
            'accepted_by' => $this->accepted_by,
            'payment_status' => $this->payment_status,
            'payment_method' => $this->payment_method,
            // Booking deposit (null when none), and what is left to pay once
            // it counts toward the fare.
            // The driver cancelled and E-Ride offers the ride again: the trip that goes on.
            'new_trip_id' => $this->rebooked_to,
            'deposit' => app(TripDepositService::class)->present($this->deposit, $this->resource),
            'amount_due' => $this->amountDueAfterDeposit(),
            'driver_reported' => $this->driverReport()->exists(),
            // E-Ride Move: no price in the app (agreed in person), photos of the load.
            'is_move' => (bool)$this->is_move,
            // Drop fare: a fixed price for this route; the rider pays exactly drop_fare_price.
            'is_drop_fare' => (bool)$this->drop_fare_id,
            'drop_fare_price' => $this->drop_fare_price !== null ? (float)$this->drop_fare_price : null,
            // Health ride: an urgent ride to care; no bidding or surge, shown in red to the driver.
            'is_health_ride' => (bool)$this->is_health_ride,
            // How many people ride, and a ride booked for someone else (ZonePayRules).
            'passenger_count' => max(1, (int)($this->passenger_count ?? 1)),
            'for_someone' => (bool)$this->for_someone,
            'rider_name' => $this->for_someone ? $this->rider_name : null,
            'rider_phone' => $this->for_someone ? $this->rider_phone : null,
            // Paid upfront once a driver accepts; at the price shown when booking; E-Ride's fee.
            'pay_upfront' => (bool)$this->pay_upfront,
            'fixed_fare' => (bool)$this->fixed_fare,
            'booking_fee' => round((float)$this->booking_fee, 2),
            'move_photos' => app(\Modules\TripManagement\Service\MoveTripService::class)->photoUrls($this->move_photos),
            'coupon_amount' => round((double)$this->coupon_amount, 2),
            'discount' => $this->discount_id === null ? null : DiscountResource::make($this->discount),
            'discount_amount' => $this->discount_amount === null ? null : round((double)$this->discount_amount, 2),
            'note' => $this->note,
            'pickup_note' => $this->pickup_note ?? null,
            // The customer's voice note for the driver: where to find them, in their own words.
            'voice_note' => app(\Modules\TripManagement\Service\TripVoiceNoteService::class)->url($this->voice_note),
            'voice_note_seconds' => $this->voice_note ? (int)$this->voice_note_seconds : null,
            'voice_note_text' => $this->voice_note ? $this->voice_note_text : null,
            'otp' => $this->otp,
            'rise_request_count' => $this->rise_request_count,
            'type' => $this->type == PARCEL ? PARCEL : ($this->ride_request_type == 'scheduled' ? 'scheduled_request' : RIDE_REQUEST),
            'is_parcel_delivery_proof_enabled' => (int)$this->is_parcel_delivery_proof_enabled,
            'scheduled_at' => $this->scheduled_at ?? null,
            'created_at' => $this->created_at,
            'entrance' => $this->entrance,
            'encoded_polyline' => $this->encoded_polyline,
            'customer_review' => !($this->customerReceivedReview == null),
            'driver_review' => !($this->driverReceivedReview == null),
            'customer_avg_rating' => $this->customer_received_reviews_avg_rating,
            'driver_avg_rating' => $this->driver_received_reviews_avg_rating,
            'current_status' => $this->current_status,
            'is_paused' => (bool)$this->is_paused,
            // Paid waiting while the trip runs, so both apps can show a live
            // timer and the charge so far.
            'waiting' => $this->current_status == ONGOING ? $this->waitingInfo() : null,
            'fare_biddings' => FareBiddingResource::collection($this->whenLoaded('fare_biddings')),
            'parcel_information' => InformationResource::make($this->whenLoaded('parcel')),
            'parcel_user_info' => UserResource::collection($this->whenLoaded('parcelUserInfo')),
            'coupon' => $this->coupon_id === null ? null : CouponResource::make($this->coupon),
            'tripStatus' => TripStatusResource::make($this->whenLoaded('tripStatus')),
            'screenshot' => $this->map_screenshot,
            'parcel_start_time' => $this->type === PARCEL ? $this->tripStatus?->ongoing : null,
            'ride_start_time' => $this->type === RIDE_REQUEST ? $this->tripStatus?->ongoing : null,
            'parcel_complete_time' => $this->type ===PARCEL ? $this->tripStatus?->completed : null,
            'ride_complete_time' => $this->type === RIDE_REQUEST && !is_null($this->tripStatus?->completed) ? $this->tripStatus?->completed : ($this->type === RIDE_REQUEST && !is_null($this->tripStatus?->cancelled) ? $this->tripStatus?->cancelled : null),
            'parcel_refund' => ParcelRefundResource::make($this->whenLoaded('parcelRefund')),
            'pickup_proof_images' => $this->type === PARCEL ? ($this->proofImage?->pickup_proof_images ?? []) : null,
            'delivery_proof_images' => $this->type === PARCEL ? ($this->proofImage?->delivery_proof_images ?? []) : null,
            'driver_safety_alert' => SafetyAlertResource::make($this->driverSafetyAlert),
            'customer_safety_alert' => SafetyAlertResource::make($this->customerSafetyAlert),
            'cancellation_reason' => $this->trip_cancellation_reason,
            // Share trip: live from the driver's acceptance until the trip ends.
            'customer_location_url' => app(\Modules\TripManagement\Service\TripShareService::class)->liveUrl($this->resource),
            'driver_location_url' => (businessConfig('enable_real_time_location_sharing', TRIP_SETTINGS)?->value ?? 0) && $this->tripNavigation ? route('locate-driver', [$this->driver_id, $this->tripNavigation->id]) : null,
        ];

        $coordinate = [];
        if ($this->whenLoaded('coordinate') && $this->coordinate) {
            $coordinate = [
                'pickup_coordinates' =>  $this->coordinate?->pickup_coordinates,
                'pickup_address' =>  $this->coordinate?->pickup_address,
                'destination_coordinates' =>  $this->coordinate?->destination_coordinates,
                'destination_address' =>  $this->coordinate?->destination_address,
                'start_coordinates' =>  $this->coordinate?->start_coordinates,
                'drop_coordinates' =>  $this->coordinate?->drop_coordinates,
                'driver_accept_coordinates' =>  $this->coordinate?->driver_accept_coordinates,
                'customer_request_coordinates' =>  $this->coordinate?->customer_request_coordinates,
                'intermediate_coordinates' =>  $this->coordinate?->intermediate_coordinates,
                'intermediate_addresses' =>  $this->coordinate?->intermediate_addresses,
                'is_reached_destination' => (bool) $this->coordinate?->is_reached_destination,
                'is_reached_1' => (bool) $this->coordinate?->is_reached_1,
                'is_reached_2' => (bool) $this->coordinate?->is_reached_2,
            ];
        }

        if ($this->fee()->exists()) {
            $fee = [
                'waiting_fee' => round((double)$this->fee->waiting_fee, 2),
                'waited_by' => $this->fee->waited_by,
                'idle_fee' => round((double)$this->fee->idle_fee, 2),
                'delay_fee' => round((double)$this->fee->delay_fee, 2),
                'delayed_by' => $this->fee->delayed_by,
                'cancellation_fee' => round((double)$this->fee->cancellation_fee, 2),
                'cancelled_by' => $this->fee->cancelled_by,
                'vat_tax' => round((double)$this->fee->vat_tax, 2),
                'admin_commission' => round((double)$this->fee->admin_commission, 2),
                'tips' => round((double)$this->fee->tips, 2),
                'distance_wise_fare' => $this->whenAppended('distance_wise_fare', $this->distance_wise_fare()),
            ];


            if (self::$key == 'distance_wise_fare') {
                $fee = ['distance_wise_fare' => round($this->distance_wise_fare(), 2)];
            }
        }

        $time = [];
        if ($this->time()->exists()) {
            $time = [
                'waiting_time' => round((double)$this->time->waiting_time, 2),
                'delay_time' => round((double)$this->time->delay_time, 2),
                'idle_time' => round((double)$this->time->idle_time),
                'actual_time' => round((double)$this->time->actual_time, 2),
                'estimated_time' => round((double)$this->time->estimated_time, 2),
            ];
        }
        return array_merge($trip_request, $coordinate, $fee, $time);
    }

    private function waitingInfo(): array
    {
        $time = $this->relationLoaded('time') ? $this->time : $this->time()->first();
        $fare = $this->type == RIDE_REQUEST
            ? $this->vehicleCategory?->tripFares?->where('zone_id', $this->zone_id)->first()
            : null;
        return [
            'is_paused' => (bool)$this->is_paused,
            'paused_since' => ($this->is_paused && $time?->idle_timestamp)
                ? \Carbon\Carbon::parse($time->idle_timestamp)->toIso8601String()
                : null,
            'idle_minutes' => round((double)($time?->idle_time ?? 0), 2),
            'fee_per_min' => (double)($fare?->idle_fee_per_min ?? 0),
            'free_minutes' => (double)(get_cache('idle_fee') ?? 0),
            'server_time' => now()->toIso8601String(),
        ];
    }
}
