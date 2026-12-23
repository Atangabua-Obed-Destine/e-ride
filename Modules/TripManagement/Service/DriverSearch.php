<?php

namespace Modules\TripManagement\Service;

use App\Jobs\ProcessPushNotifications;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\TripManagement\Entities\TempTripNotification;
use Modules\TripManagement\Entities\TripRequest;
use Modules\TripManagement\Lib\SearchSettings;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;
use Throwable;

/**
 * Which drivers are asked for a trip, and when the next ones are.
 *
 * The nearest 8 are rung first; every 20 seconds the next nearest, further and further out,
 * until somebody takes it or the request ends. With few drivers around they are all rung in the
 * first round, so a small city waits for nothing; in a big one a request does not ring five
 * hundred phones. Drivers who come online meanwhile are rung in the next round.
 *
 * Drivers are found by how far they are, whatever area their phone names. Those seen in the
 * last minutes come first; a phone silent for an hour may only be in a pocket, so it is rung
 * later; one silent for 6 hours is not there.
 */
class DriverSearch
{
    /**
     * The drivers to ring now for this trip; also notes on the trip how far it has reached and
     * when the next round is. $maxKm: the furthest (an emergency reaches further).
     * @return Collection of last positions with their user, nearest first
     */
    public function next(TripRequest $trip, float $maxKm, callable $near, ?string $exceptDriverId = null): Collection
    {
        $all = $this->allAtOnce($trip);
        $asked = TempTripNotification::where('trip_request_id', $trip->id)->pluck('user_id')->map(fn($id) => (string)$id)->all();
        if ($exceptDriverId) {
            $asked[] = (string)$exceptDriverId;
        }
        $cityMax = SearchSettings::maxKm($trip->zone_id);
        $steps = $all ? [max($maxKm, $cityMax)] : SearchSettings::steps($trip->zone_id);
        $batch = $all ? SearchSettings::BATCH_ALL : SearchSettings::BATCH;
        $round = (int)$trip->search_round + 1;

        // Everybody within the furthest reach, once; the rounds choose among them.
        $everyone = $this->sorted($near(end($steps)), $trip)->reject(fn($d) => in_array((string)$d->user_id, $asked, true))->values();
        $picked = collect();
        $km = end($steps);
        foreach (array_slice($steps, min($round - 1, count($steps) - 1)) as $step) {
            $km = $step;
            $within = $everyone->filter(fn($d) => $d->distance <= $step);
            // Silent phones wait for the second round, unless nobody else is there.
            $lively = $within->filter(fn($d) => $d->silence <= SearchSettings::FRESH_MINUTES);
            $picked = ($round === 1 && $lively->isNotEmpty() ? $lively : $within)->take($batch)->values();
            if ($picked->count() >= $batch) {
                break;
            }
        }
        // One lively driver near and ten silent ones: ring the silent ones as well, now. A
        // small city has no time to lose.
        if ($round === 1 && $picked->count() < $batch) {
            $picked = $picked->concat($everyone->reject(fn($d) => $picked->contains('user_id', $d->user_id))->take($batch - $picked->count()))->values();
        }

        $this->note($trip, ['search_km' => $km, 'search_round' => min(200, $round), 'search_asked' => (int)$trip->search_asked + $picked->count(),
            'search_next_at' => $all ? null : now()->addSeconds(SearchSettings::EVERY_SECONDS)]);
        return $picked;
    }

    /** Asked again from the start: the price changed. */
    public function again(TripRequest $trip): void
    {
        TempTripNotification::where('trip_request_id', $trip->id)->delete();
        $this->note($trip, ['search_round' => 0, 'search_next_at' => null]);
    }

    /** The next round of every waiting request whose time has come. Every 15 seconds. @return int how many */
    public function tick(?Carbon $now = null): int
    {
        $now ??= now();
        $n = 0;
        $due = TripRequest::with(['coordinate', 'parcel', 'customer'])->where('current_status', PENDING)->whereNull('driver_id')
            ->whereNotNull('search_next_at')->where('search_next_at', '<=', $now->format('Y-m-d H:i:s'))->orderBy('search_next_at')->limit(200)->get();
        foreach ($due as $trip) {
            // Claimed first: two runs at the same moment must not ring the same phones.
            $mine = DB::table('trip_requests')->where('id', $trip->id)->where('current_status', PENDING)->where('search_round', $trip->search_round)
                ->where('search_next_at', $trip->getRawOriginal('search_next_at'))->update(['search_next_at' => $now->copy()->addSeconds(SearchSettings::EVERY_SECONDS)->format('Y-m-d H:i:s')]);
            if ($mine !== 1) {
                continue;
            }
            try {
                ProcessPushNotifications::dispatchSync(radius: SearchSettings::maxKm($trip->zone_id), trip: $trip, parcelWeight: $trip->parcel?->weight, skipNotified: true);
                $n++;
            } catch (Throwable $e) {
                Log::error('Driver search round failed: ' . $e->getMessage(), ['trip' => $trip->id]);
            }
        }
        return $n;
    }

    /** Emergencies, trucks and rides booked ahead ring everybody near at once. */
    private function allAtOnce(TripRequest $trip): bool
    {
        return $trip->is_health_ride || $trip->is_move || $trip->ride_request_type === SCHEDULED;
    }

    /**
     * Nearest first, a phone just seen before one not heard of for a while: 15 minutes of silence
     * count like one more kilometre. Only drivers who may work in this city.
     */
    private function sorted(iterable $drivers, TripRequest $trip): Collection
    {
        $rows = collect($drivers)->each(function ($d) {
            $d->silence = $d->updated_at ? max(0, $d->updated_at->diffInMinutes(now())) : 99999;
            $d->distance = (float)$d->distance;
        })->filter(fn($d) => $d->silence <= SearchSettings::SILENT_HOURS * 60);
        return $this->allowedHere($rows, $trip->zone_id)
            ->sortBy(fn($d) => $d->distance + min(4, $d->silence / 15))->values();
    }

    /** Where a city asks its own papers of drivers (City settings: visiting drivers "approval"), only its drivers and those approved for it. */
    private function allowedHere(Collection $drivers, ?string $zoneId): Collection
    {
        $city = Cities::ofZone($zoneId);
        if (!$city || $drivers->isEmpty() || CitySettings::get('visiting_drivers', $city, 'allowed') !== 'approval') {
            return $drivers;
        }
        $here = Cities::together($city);
        $ids = $drivers->pluck('user_id')->all();
        $home = DB::table('driver_details')->whereIn('user_id', $ids)->whereIn('home_city_id', $here)->pluck('user_id')->map(fn($i) => (string)$i)->flip();
        $permit = DB::table('driver_city_permits')->whereIn('driver_id', $ids)->where('city_id', $city['area_id'])->where('status', 'approved')
            ->where(fn($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', today()->toDateString()))->pluck('driver_id')->map(fn($i) => (string)$i)->flip();
        return $drivers->filter(fn($d) => isset($home[(string)$d->user_id]) || isset($permit[(string)$d->user_id]))->values();
    }

    /** On the trip, without touching updated_at: that one says how long the request has waited. */
    private function note(TripRequest $trip, array $values): void
    {
        DB::table('trip_requests')->where('id', $trip->id)->update($values);
        $trip->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }
}
