<?php

namespace Modules\ZoneManagement\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;

/**
 * What a city's own trips teach: how much longer its roads are than the straight line, and how
 * fast trips go there from door to door. Used for the price and the time when no map answers.
 * The middle of the last 180 days' completed rides; a city with fewer than 30 keeps what it has.
 */
class CitiesLearn extends Command
{
    private const ENOUGH = 30;

    protected $signature = 'cities:learn {--dry : Only show}';

    protected $description = 'Learn road length and speed per city from completed trips';

    public function handle(): int
    {
        foreach (City::whereNull('parent_id')->whereNotNull('zone_id')->get() as $city) {
            $rows = DB::table('trip_requests as t')->join('trip_request_coordinates as c', 'c.trip_request_id', '=', 't.id')->join('trip_status as s', 's.trip_request_id', '=', 't.id')
                ->where('t.zone_id', $city->zone_id)->where('t.type', RIDE_REQUEST)->where('t.current_status', COMPLETED)->where('t.route_estimated', 0)->where('t.is_move', 0)
                ->where('t.created_at', '>', now()->subDays(180))->whereNotNull('s.ongoing')->whereNotNull('s.completed')->orderByDesc('t.created_at')->limit(2000)
                ->selectRaw('t.estimated_distance km, TIMESTAMPDIFF(SECOND, s.ongoing, s.completed) sec, ST_Distance_Sphere(c.pickup_coordinates, c.destination_coordinates) / 1000 straight')->get();
            $factors = $rows->filter(fn($r) => $r->straight >= 1 && $r->km >= $r->straight && $r->km <= $r->straight * 4)->map(fn($r) => $r->km / $r->straight);
            // A trip ended by a tap a minute later, or left open overnight, says nothing about speed.
            $speeds = $rows->filter(fn($r) => $r->km >= 1 && $r->sec > 120)->map(fn($r) => $r->km / ($r->sec / 3600))->filter(fn($v) => $v >= 5 && $v <= 90);
            $new = [];
            if ($factors->count() >= self::ENOUGH) {
                $new['route_factor'] = round(min(2.2, max(1.1, $factors->median())), 2);
            }
            if ($speeds->count() >= self::ENOUGH) {
                $new['speed_kmh'] = round(min(60, max(8, $speeds->median())), 1);
            }
            $this->line("{$city->name}: {$factors->count()} trips for the roads, {$speeds->count()} for the speed" . ($new ? ' → ' . json_encode($new) : ', kept as it is'));
            if ($new && !$this->option('dry')) {
                $city->update($new + ['learned_at' => now()]);
            }
        }
        Cities::forget();
        return self::SUCCESS;
    }
}
