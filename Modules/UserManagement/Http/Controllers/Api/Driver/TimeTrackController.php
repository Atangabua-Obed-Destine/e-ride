<?php

namespace Modules\UserManagement\Http\Controllers\Api\Driver;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\UserManagement\Service\Interfaces\DriverAvailabilityScheduleServiceInterface;
use Modules\UserManagement\Service\Interfaces\DriverDetailServiceInterface;
use Modules\UserManagement\Service\Interfaces\TimeTrackServiceInterface;
use Modules\UserManagement\Transformers\TimeTrackResource;

class TimeTrackController extends Controller
{
    protected $timeTrackService;
    protected $driverDetailService;
    protected $driverAvailabilityScheduleService;

    public function __construct(TimeTrackServiceInterface $timeTrackService, DriverDetailServiceInterface $driverDetailService, DriverAvailabilityScheduleServiceInterface $driverAvailabilityScheduleService)
    {
        $this->timeTrackService = $timeTrackService;
        $this->driverDetailService = $driverDetailService;
        $this->driverAvailabilityScheduleService = $driverAvailabilityScheduleService;
    }


    /**
     * Store a newly created resource in storage.
     * @return JsonResponse
     */
    public function store(): JsonResponse
    {
        $id = auth('api')->id();
        $track = $this->today($id, $this->driverDetailService->findOneBy(criteria: ['user_id' => $id])?->is_online == 1);

        $previousTrackCriteria = [
            'user_id' => $id,
            'date' => date('Y-m-d', strtotime('yesterday'))
        ];
        $previousTrack = $this->timeTrackService->findOneBy(criteria: $previousTrackCriteria,
            relations: ['latestLog'], orderBy: ['created_at' => 'desc']);

        if ($previousTrack) {
            $previousDayEnd = now()->subDay()->endOfDay();
            // The log keeps hours only: they are yesterday's, not today's (it used to count below zero).
            if ($previousTrack->latestLog && !$previousTrack->latestLog->offline_at) {
                $previousTrack->latestLog()->update([
                    'offline_at' => $previousDayEnd
                ]);
                $previousTrack->total_online += (int)Carbon::parse(now()->subDay()->toDateString() . ' ' . $previousTrack->latestLog->online_at)->diffInMinutes($previousDayEnd, true);
            }
            if ($previousTrack->last_ride_started_at && !$previousTrack->last_ride_completed_at) {
                $previousTrack->last_ride_completed_at = $previousDayEnd;
                $previousTrack->total_driving += (int)Carbon::parse(now()->subDay()->toDateString() . ' ' . $previousTrack->last_ride_started_at)->diffInMinutes($previousDayEnd, true);

                if ($track->isClean('date')) {
                    $track->last_ride_started_at = now();
                    $track->save();
                }
            }
            $previousTrack->save();
        }

        $track->load('latestLog');
        $totalOnline = $track->total_online;
        if ($track->latestLog?->online_at && !$track->latestLog?->offline_at) {
            $totalOnline += Carbon::parse($track->latestLog->online_at)->diffInMinutes(now());
        }
        $track->setAttribute('total_online', $totalOnline);
        // Online and not on a trip. Added up trip by trip, it counted the same wait more than once.
        $track->setAttribute('total_idle', max(0, (int)$totalOnline - (int)$track->total_driving));
        $data = TimeTrackResource::make($track);
        return response()->json(responseFormatter(constant: DEFAULT_UPDATE_200, content: $data));
    }


    /**
     * Online or offline, as the driver asks. The app says which one it wants (`online`): asked
     * twice, or with an app that was behind, the answer stays what the driver chose. An app from
     * before that sends nothing and gets the other state, as always.
     */
    public function onlineStatus(Request $request): JsonResponse
    {
        $id = auth('api')->id();
        $details = $this->driverDetailService->findOneBy(criteria: ['user_id' => $id]);
        if ($details->isCurrentlyPaused()) {
            return response()->json(responseFormatter(ACCOUNT_PAUSED), 403);
        }
        $isOnline = $details['is_online'] == 1;
        $goOnline = $request->has('online') ? $request->boolean('online') : !$isOnline;
        if ($goOnline === $isOnline) {
            return response()->json(responseFormatter(constant: DEFAULT_STATUS_UPDATE_200, content: ['is_online' => (int)$isOnline]));
        }
        if ($details['availability_status'] == 'on_trip') {

            return response()->json(responseFormatter(OFFLINE_403), 403);
        }
        if ($goOnline && !$this->driverAvailabilityScheduleService->canGoOnline($id)) {
            return response()->json(responseFormatter(OUT_OF_AVAILABILITY_403), 403);
        }

        $track = $this->today($id, $isOnline);
        if ($goOnline) {
            $track->total_offline += $track->latestLog?->offline_at ? (int)Carbon::parse($track->latestLog->offline_at)->diffInMinutes(now(), true) : 0;
            $track->save();
            $track->logs()->create(['online_at' => now()]);
        } else {
            $track->total_online += $track->latestLog?->online_at ? (int)Carbon::parse($track->latestLog->online_at)->diffInMinutes(now(), true) : 0;
            $track->save();
            $track->latestLog?->update(['offline_at' => now()]);
        }
        $this->driverDetailService->updatedBy(criteria: ['user_id' => $id], data: [
            'is_online' => (int)$goOnline,
            'availability_status' => $goOnline ? 'available' : 'unavailable',
            'is_offline_by_schedule' => 0,
        ]);

        return response()->json(responseFormatter(constant: DEFAULT_STATUS_UPDATE_200, content: ['is_online' => (int)$goOnline]));
    }

    /**
     * Today's log, made at the first call of the day. Opening the app never puts a driver online:
     * it did, without the app knowing, and their first tap on the switch then took them offline.
     */
    private function today(string $id, bool $isOnline): mixed
    {
        $track = $this->timeTrackService->findOneBy(criteria: ['user_id' => $id, 'date' => date('Y-m-d')], relations: ['latestLog'], orderBy: ['created_at' => 'desc']);
        if (!$track) {
            $track = $this->timeTrackService->create(['user_id' => $id, 'date' => now()]);
            // Online since before midnight.
            if ($isOnline) {
                $track->logs()->create(['online_at' => now()]);
            }
            $track->load('latestLog');
        }
        return $track;
    }
}
