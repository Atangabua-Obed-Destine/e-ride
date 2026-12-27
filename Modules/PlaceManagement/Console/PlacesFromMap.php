<?php

namespace Modules\PlaceManagement\Console;

use Illuminate\Console\Command;
use Modules\PlaceManagement\Service\OpenMapImport;
use Modules\ZoneManagement\Lib\Cities;

/**
 * Brings the hotels, hospitals, pharmacies, sights... of a city from OpenStreetMap, to be checked
 * by somebody at E-Ride before customers see them (Explore > From the map).
 *   php artisan places:from-map douala yaounde buea limbe
 */
class PlacesFromMap extends Command
{
    protected $signature = 'places:from-map {city* : city names or ids}';

    protected $description = 'Bring the places of a city from OpenStreetMap, to check before they show in Explore';

    public function handle(OpenMapImport $import): int
    {
        $failed = false;
        foreach ($this->argument('city') as $i => $name) {
            $city = ctype_digit((string)$name) ? Cities::get($name) : Cities::find($name);
            if (!$city) {
                $this->error("$name: no such city");
                $failed = true;
                continue;
            }
            $i > 0 && sleep(5);   // A free server: not one city right after the other.
            $done = $import->draw($city);
            if ($done['error']) {
                $this->error($city['name'] . ': ' . $done['error']);
                $failed = true;
                continue;
            }
            $this->info($city['name'] . ': ' . (array_sum($done['added']) ?: 'nothing new') . ($done['added'] ? ' (' . collect($done['added'])->map(fn($n, $k) => "$k $n")->implode(', ') . ')' : ''));
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
