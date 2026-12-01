<?php

namespace Modules\TripManagement\Service;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\Gateways\Traits\SmsGatewayForMessage;
use Modules\TripManagement\Entities\TripRequest;
use Throwable;

/**
 * Texts to the person a ride was booked for (ZonePayRules, "someone else"). They may not
 * have the app: once the ride is paid and the driver sets off, they get the driver, the car,
 * the code that starts the ride and the live link. Sent once per trip, by the SMS gateway
 * switched on in the admin (3rd party > SMS); nothing is sent when none is on.
 */
class RiderMessenger
{
    public function driverComing(TripRequest $trip): bool
    {
        if (!$trip->for_someone || !$trip->rider_phone) {
            return false;
        }
        if (!Cache::add('rider_sms:' . $trip->id . ':coming', 1, now()->addDay())) {
            return false; // already sent
        }
        $trip->loadMissing(['customer', 'driver', 'vehicle.model', 'vehicle.brand']);
        $locale = $trip->customer?->current_language_key === 'fr' ? 'fr' : 'en';
        $car = trim(implode(' ', array_filter([$trip->vehicle?->brand?->name, $trip->vehicle?->model?->name, $trip->vehicle?->color])));
        $link = app(TripShareService::class)->url($trip);
        $parts = [
            translate(key: '{booker} booked an E-Ride for you, already paid.', replace: [
                'booker' => trim((string)$trip->customer?->first_name) ?: 'E-Ride',
            ], locale: $locale),
            translate(key: 'Driver: {driver}, {car}, plate {plate}.', replace: [
                'driver' => trim((string)$trip->driver?->first_name),
                'car' => $car ?: translate(key: 'car', locale: $locale),
                'plate' => (string)$trip->vehicle?->licence_plate_number,
            ], locale: $locale),
        ];
        if ($trip->otp && (businessConfig('driver_otp_confirmation_for_trip', TRIP_SETTINGS)?->value ?? 0)) {
            $parts[] = translate(key: 'Give the driver this code to start: {code}.', replace: ['code' => $trip->otp], locale: $locale);
        }
        if ($link) {
            $parts[] = translate(key: 'Follow the car: {link}', replace: ['link' => $link], locale: $locale);
        }
        $text = implode(' ', $parts);
        try {
            $result = (new class {
                use SmsGatewayForMessage;
            })::send($trip->rider_phone, $text);
        } catch (Throwable $e) {
            $result = 'error: ' . $e->getMessage();
        }
        if ($result !== 'success') {
            Log::info('Rider SMS not sent', ['trip' => $trip->ref_id, 'result' => $result]);
            return false;
        }
        return true;
    }
}
