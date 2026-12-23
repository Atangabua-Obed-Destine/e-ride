<?php

namespace Modules\ZoneManagement\Console;

use Illuminate\Console\Command;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;
use Modules\ZoneManagement\Service\CityTagger;

class CitiesSeed extends Command
{
    protected $signature = 'cities:seed';

    protected $description = 'Add the towns of Cameroon E-Ride does not know yet, and put every row in its city';

    public function handle(CityTagger $tagger): int
    {
        $added = CityList::seed();
        $this->info(count($added) . ' cities added. Open: ' . (implode(', ', array_column(Cities::open(), 'name')) ?: 'none'));
        foreach ($tagger->run() as $table => $n) {
            $this->line("  $table: $n");
        }
        return self::SUCCESS;
    }
}
