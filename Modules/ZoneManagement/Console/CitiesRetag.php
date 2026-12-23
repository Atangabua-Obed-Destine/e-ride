<?php

namespace Modules\ZoneManagement\Console;

use Illuminate\Console\Command;
use Modules\ZoneManagement\Service\CityTagger;

class CitiesRetag extends Command
{
    protected $signature = 'cities:retag {table?* : Only these tables}';

    protected $description = 'Put shops, places, homes, jobs, buses and people in their city and ride area again';

    public function handle(CityTagger $tagger): int
    {
        foreach ($tagger->run($this->argument('table') ?: null) as $table => $n) {
            $this->line("$table: $n");
        }
        return self::SUCCESS;
    }
}
