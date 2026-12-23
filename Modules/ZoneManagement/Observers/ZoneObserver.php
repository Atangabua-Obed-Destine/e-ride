<?php

namespace Modules\ZoneManagement\Observers;

use Modules\ZoneManagement\Entities\Zone;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Service\CityTagger;

class ZoneObserver
{
    /** An area drawn, changed, switched or removed: what stands in it is worked out again, after the answer. */
    private function changed(): void
    {
        Cities::forget();
        static $asked = false;
        if (!$asked) {
            $asked = true;
            app()->terminating(function () {
                try {
                    app(CityTagger::class)->run();
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::error('Rows not put in their city again: ' . $e->getMessage());
                }
            });
        }
    }

    /**
     * Handle the Zone "created" event.
     */
    public function created(Zone $zone): void
    {
        // Get the latest Zone with a readable_id
        $latestZone = Zone::withTrashed()->whereNotNull('readable_id')->orderBy('readable_id', 'desc')->first();
        $newId = $latestZone ? ((int) $latestZone->readable_id + 1) : 1;
        // Set the new readable_id
        $zone->readable_id = $newId;
        $zone->saveQuietly();
        $this->changed();
    }

    /**
     * Handle the Zone "updated" event.
     */
    public function updated(Zone $zone): void
    {
        if ($zone->wasChanged(['coordinates', 'is_active', 'name'])) {
            $this->changed();
        }
    }

    /**
     * Handle the Zone "deleted" event.
     */
    public function deleted(Zone $zone): void
    {
        $this->changed();
    }

    /**
     * Handle the Zone "restored" event.
     */
    public function restored(Zone $zone): void
    {
        $this->changed();
    }

    /**
     * Handle the Zone "force deleted" event.
     */
    public function forceDeleted(Zone $zone): void
    {
        //
    }
}
