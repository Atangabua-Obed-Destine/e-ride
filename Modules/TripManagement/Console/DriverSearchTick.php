<?php

namespace Modules\TripManagement\Console;

use Illuminate\Console\Command;
use Modules\TripManagement\Service\DriverSearch;

class DriverSearchTick extends Command
{
    protected $signature = 'driver-search:tick';

    protected $description = 'Ring the next drivers for requests nobody has taken yet';

    public function handle(DriverSearch $search): int
    {
        $n = $search->tick();
        $n && $this->info("$n requests: next drivers rung");
        return self::SUCCESS;
    }
}
