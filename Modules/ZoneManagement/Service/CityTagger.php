<?php

namespace Modules\ZoneManagement\Service;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\ZoneManagement\Lib\Cities;

/**
 * Puts every row that stands somewhere in its city and its ride area again: after an area is
 * drawn or changed, a city is added, or rows were made before their city existed.
 * Changes only city_id and zone_id, and never touches updated_at.
 */
class CityTagger
{
    /** table => [latitude, longitude, a written city, has a ride area, the written city counts first] */
    public const TABLES = [
        'stores' => ['latitude', 'longitude', null, true, false],
        'places' => ['latitude', 'longitude', null, true, false],
        'landmarks' => ['latitude', 'longitude', null, true, false],
        'listings' => ['latitude', 'longitude', null, true, false],
        'market_shops' => ['pickup_lat', 'pickup_lng', 'area_label', false, false],
        'market_venues' => ['latitude', 'longitude', 'city', false, false],
        'job_posts' => ['lat', 'lng', 'area_label', false, false],
        // A bus leaves from the city it says, wherever its office is.
        'bus_agencies' => ['lat', 'lng', 'origin_city', false, true],
        'bus_destinations' => [null, null, 'city', false, true],
        'user_last_locations' => ['latitude', 'longitude', null, true, false],
    ];

    /** @return array<string, int> table => rows changed */
    public function run(?array $tables = null): array
    {
        Cities::forget();
        $changed = [];
        foreach (self::TABLES as $table => [$latCol, $lngCol, $textCol, $hasZone, $textFirst]) {
            if (($tables && !in_array($table, $tables, true)) || !Schema::hasTable($table) || !Schema::hasColumn($table, 'city_id')) {
                continue;
            }
            $changed[$table] = 0;
            $columns = array_filter(['id', 'city_id', $latCol, $lngCol, $textCol, $hasZone ? 'zone_id' : null]);
            DB::table($table)->select($columns)->orderBy('id')->chunk(500, function ($rows) use ($table, $latCol, $lngCol, $textCol, $hasZone, $textFirst, &$changed) {
                foreach ($rows as $row) {
                    $lat = $latCol ? $row->$latCol : null;
                    $lng = $lngCol ? $row->$lngCol : null;
                    $byText = $textCol ? Cities::find($row->$textCol) : null;
                    $city = $textFirst ? ($byText ?? Cities::at($lat, $lng)) : (Cities::at($lat, $lng) ?? $byText);
                    $new = ['city_id' => $city['id'] ?? null] + ($hasZone ? ['zone_id' => Cities::zoneAt($lat, $lng)['id'] ?? null] : []);
                    if ((string)$new['city_id'] !== (string)$row->city_id || ($hasZone && $new['zone_id'] !== $row->zone_id)) {
                        DB::table($table)->where('id', $row->id)->update($new);
                        $changed[$table]++;
                    }
                }
            });
        }
        // Shops without a pickup point: where their owner is.
        if (Schema::hasColumn('market_shops', 'city_id') && Schema::hasColumn('users', 'city_id')) {
            $changed['market_shops'] = ($changed['market_shops'] ?? 0) + DB::table('market_shops as s')->join('users as u', 'u.id', '=', 's.user_id')->whereNull('s.city_id')->whereNotNull('u.city_id')->update(['s.city_id' => DB::raw('u.city_id')]);
        }
        // People: where they were last seen. Tours: where their area is.
        if (Schema::hasColumn('users', 'city_id')) {
            $changed['users'] = DB::table('users')->join('user_last_locations as l', 'l.user_id', '=', 'users.id')
                ->whereNotNull('l.city_id')->where(fn($q) => $q->whereNull('users.city_id')->orWhereColumn('users.city_id', '!=', 'l.city_id'))
                ->update(['users.city_id' => DB::raw('l.city_id')]);
        }
        if (Schema::hasTable('tours') && Schema::hasColumn('tours', 'city_id')) {
            foreach (DB::table('tours')->whereNotNull('zone_id')->get(['id', 'zone_id', 'city_id']) as $tour) {
                $city = Cities::ofZone($tour->zone_id)['id'] ?? null;
                if ($city && (string)$city !== (string)$tour->city_id) {
                    $changed['tours'] = ($changed['tours'] ?? 0) + DB::table('tours')->where('id', $tour->id)->update(['city_id' => $city]);
                }
            }
        }
        return $changed;
    }
}
