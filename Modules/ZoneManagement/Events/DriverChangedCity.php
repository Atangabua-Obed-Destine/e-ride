<?php

namespace Modules\ZoneManagement\Events;

/** A driver's phone is now in another city (null: in none). */
class DriverChangedCity
{
    public function __construct(public string $driverId, public ?int $cityId)
    {
    }
}
