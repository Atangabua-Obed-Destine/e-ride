<?php

namespace Modules\ZoneManagement\Lib;

use Illuminate\Http\JsonResponse;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusDeparture;
use Modules\BusManagement\Entities\BusDestination;
use Modules\BusManagement\Lib\BusSettings;
use Modules\ZoneManagement\Entities\City;
use Throwable;

/**
 * Can E-Ride take somebody from here to there? One answer for the estimate, the booking and the
 * map: the ride area, or why not in words a person understands (not open here yet, another city
 * and the buses that go there, just outside the area).
 */
class RideArea
{
    /** The area serving this point for this person: ['id', 'name'], or null. Testers may use a city being prepared. */
    public static function at(float|string|null $lat, float|string|null $lng, $user = null): ?array
    {
        $zone = Cities::zoneAt($lat, $lng);
        if (!$zone) {
            return null;
        }
        $city = Cities::ofZone($zone['id']);
        return !$city || CitySettings::on('ride', $city, self::tester($user)) || CitySettings::on('parcel', $city, self::tester($user)) ? $zone : null;
    }

    public static function tester($user): bool
    {
        return (bool)($user?->is_test_account ?? false);
    }

    /**
     * A trip from one point to another: ['zone' => area] when it can be made, else ['problem' => answer].
     * $service: ride, parcel, move or emergency. The answer names it, so the app says the right thing:
     * a bus is for a passenger, never for a parcel, a house move or somebody who is ill.
     */
    public static function trip(float $fromLat, float $fromLng, float $toLat, float $toLng, $user = null, string $service = 'ride'): array
    {
        $fromCity = Cities::at($fromLat, $fromLng);
        $toCity = Cities::at($toLat, $toLng);
        $area = self::at($fromLat, $fromLng, $user);
        if ($area && ($city = Cities::ofZone($area['id'])) && !CitySettings::on($service, $city, self::tester($user))) {
            return ['problem' => self::answer('service_off_403', translate(key: match ($service) {
                'parcel' => 'Parcels are not available in {city} right now.',
                'move' => 'House moves are not available in {city} right now.',
                'emergency' => 'Emergency rides are not available in {city} right now. Book a normal ride.',
                default => 'Rides are not available in {city} right now.',
            }, replace: ['city' => Cities::label($city)]), ['city' => self::city($city), 'service' => $service])];
        }
        $toArea = $area && Cities::zoneAt($toLat, $toLng);
        // Both ends in the same area (tested against that area itself: areas may touch).
        if ($area && $toArea && self::inArea($area['id'], $toLat, $toLng)) {
            return ['zone' => $area];
        }
        // Two cities: too far for a ride, and that is what buses are for.
        if ($fromCity && $toCity && $fromCity['area_id'] !== $toCity['area_id']) {
            $buses = $service === 'ride' ? self::buses($fromCity, $toCity) : null;
            return ['problem' => self::answer('between_cities_403', translate(key: match (true) {
                $service === 'parcel' => '{from} and {to} are two cities. E-Ride parcels stay inside one city.',
                $service === 'move' => '{from} and {to} are two cities. E-Ride house moves stay inside one city.',
                $service === 'emergency' => '{to} is another city, too far for an E-Ride driver. Choose a hospital in {from}, or call an ambulance.',
                $buses['departures'] > 0 => '{from} to {to} is a trip between two cities. Take the bus: tickets are in E-Ride.',
                default => '{from} to {to} is a trip between two cities. E-Ride rides stay inside one city.',
            }, replace: ['from' => Cities::label($fromCity), 'to' => Cities::label($toCity)]),
                ['from' => self::city($fromCity), 'to' => self::city($toCity), 'bus' => $buses, 'service' => $service])];
        }
        if (!$area) {
            if ($fromCity) {
                $paused = Cities::area($fromCity)['status'] === City::PAUSED;
                return ['problem' => self::answer('city_not_open_403', $paused
                    ? translate(key: 'E-Ride rides are paused in {city} right now.', replace: ['city' => Cities::label($fromCity)])
                    : translate(key: 'E-Ride rides are not in {city} yet.', replace: ['city' => Cities::label($fromCity)]), ['city' => self::city($fromCity)])];
            }
            return ['problem' => self::answer('zone_404', translate('This pickup is outside the areas E-Ride serves.'))];
        }
        return ['problem' => self::answer('outside_area_403', translate(key: 'This destination is outside the {city} area E-Ride serves.', replace: [
            'city' => Cities::label(Cities::ofZone($area['id'])) ?? $area['name']]), ['city' => self::city(Cities::ofZone($area['id']))])];
    }

    /** What the apps show of a city. */
    public static function city(?array $city): ?array
    {
        if (!$city) {
            return null;
        }
        $area = Cities::area($city);
        return ['id' => $city['id'], 'name' => Cities::label($city), 'slug' => $city['slug'], 'status' => $area['status'],
            'latitude' => $city['lat'], 'longitude' => $city['lng'], 'zone_id' => $area['zone_id']];
    }

    /** Buses from one city to another in the coming 3 days: how many, and the next one. */
    public static function buses(array $from, array $to): array
    {
        $none = ['departures' => 0, 'next' => null, 'from' => null, 'to' => null];
        try {
            if (!CitySettings::on('bus', $from) || !BusSettings::enabled()) {
                return $none;
            }
            $rows = BusDeparture::whereIn('agency_id', BusAgency::query()->bookable()->whereIn('city_id', Cities::together($from))->select('id'))
                ->whereIn('destination_id', BusDestination::whereIn('city_id', Cities::together($to))->where('active', true)->select('id'))
                ->whereIn('status', BusDeparture::OPEN)->whereNotNull('vehicle_id')
                ->whereBetween('date', [today()->toDateString(), today()->addDays(3)->toDateString()])
                ->with(['agency:id,origin_city', 'destination:id,city'])->orderBy('date')->orderBy('time')->limit(60)->get()
                ->filter(fn($d) => $d->leavesAt()->isFuture())->values();
            $first = $rows->first();
            return $first ? ['departures' => $rows->count(), 'next' => $first->leavesAt()->toIso8601String(),
                // As the bus search wants them, word for word.
                'from' => $first->agency->origin_city, 'to' => $first->destination->city] : $none;
        } catch (Throwable) {
            return $none;
        }
    }

    private static function inArea(string $zoneId, float $lat, float $lng): bool
    {
        return Cities::inZone($zoneId, $lat, $lng);
    }

    private static function answer(string $code, string $message, array $data = []): JsonResponse
    {
        return response()->json(responseFormatter(constant: ['response_code' => $code, 'message' => $message], content: $data ?: null), 403);
    }
}
