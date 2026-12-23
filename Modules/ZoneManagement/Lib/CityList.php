<?php

namespace Modules\ZoneManagement\Lib;

use Illuminate\Support\Str;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Entities\Zone;

/**
 * The towns of Cameroon E-Ride knows from the start (centres from OpenStreetMap), so a bus to
 * Kribi, a shop in Dschang or somebody waiting in Garoua has a city before E-Ride rides there.
 * cities:seed adds the missing ones and never changes a city that exists.
 */
class CityList
{
    /** name, name in French when it differs, region, latitude, longitude, reach in km, other spellings, served with */
    public const TOWNS = [
        ['Bamenda', null, 'northwest', 5.9614, 10.1517, 15, ['bda', 'abakwa']],
        ['Kumbo', null, 'northwest', 6.2109, 10.6868, 10, ['banso', 'nso']],
        ['Wum', null, 'northwest', 6.3878, 10.0766, 8, []],
        ['Ndop', null, 'northwest', 5.9892, 10.4362, 8, []],
        ['Nkambe', null, 'northwest', 6.5784, 10.7062, 8, []],
        ['Mbengwi', null, 'northwest', 6.0032, 10.0138, 8, []],
        ['Bali', null, 'northwest', 5.8879, 10.011, 8, []],
        ['Fundong', null, 'northwest', 6.2803, 10.2841, 8, []],
        ['Santa', null, 'northwest', 5.7962, 10.1625, 8, []],
        ['Batibo', null, 'northwest', 5.8382, 9.8888, 8, []],
        ['Buea', 'Buéa', 'southwest', 4.1568, 9.2316, 9, ['fako']],
        ['Limbe', 'Limbé', 'southwest', 4.0103, 9.2071, 9, ['victoria'], 'buea'],
        ['Kumba', null, 'southwest', 4.6378, 9.4409, 10, []],
        ['Mamfe', 'Mamfé', 'southwest', 5.7528, 9.3152, 8, []],
        ['Tiko', null, 'southwest', 4.0756, 9.365, 6, [], 'buea'],
        ['Mutengene', null, 'southwest', 4.0901, 9.317, 5, [], 'buea'],
        ['Muyuka', null, 'southwest', 4.2862, 9.4077, 8, []],
        ['Mundemba', null, 'southwest', 4.969, 8.9094, 8, []],
        ['Fontem', null, 'southwest', 5.4885, 9.8557, 8, []],
        ['Douala', null, 'littoral', 4.0429, 9.7062, 25, ['dla', 'duala']],
        ['Nkongsamba', null, 'littoral', 4.9525, 9.9392, 10, []],
        ['Edea', 'Édéa', 'littoral', 3.799, 10.1266, 10, []],
        ['Loum', null, 'littoral', 4.7201, 9.7275, 8, []],
        ['Manjo', null, 'littoral', 4.8475, 9.823, 8, []],
        ['Mbanga', null, 'littoral', 4.4991, 9.5657, 8, []],
        ['Yabassi', null, 'littoral', 4.4604, 9.9709, 10, []],
        ['Dibombari', null, 'littoral', 4.1785, 9.6558, 8, []],
        ['Penja', null, 'littoral', 4.6408, 9.6829, 8, []],
        ['Yaounde', 'Yaoundé', 'centre', 3.869, 11.5213, 25, ['yde', 'ongola', 'yaoundé centre']],
        ['Mbalmayo', null, 'centre', 3.5152, 11.5031, 10, []],
        ['Obala', null, 'centre', 4.1657, 11.5347, 8, []],
        ['Bafia', null, 'centre', 4.7399, 11.2206, 10, []],
        ['Eseka', 'Éséka', 'centre', 3.6413, 10.7742, 10, []],
        ['Nanga-Eboko', null, 'centre', 4.6666, 12.3731, 8, []],
        ['Mfou', null, 'centre', 3.7159, 11.6432, 10, []],
        ['Akonolinga', null, 'centre', 3.7734, 12.2449, 10, []],
        ['Soa', null, 'centre', 3.9782, 11.5931, 8, []],
        ['Ntui', null, 'centre', 4.4459, 11.6281, 10, []],
        ['Bafoussam', null, 'west', 5.4759, 10.4218, 12, ['bafsam', 'bafoussam 1']],
        ['Dschang', null, 'west', 5.447, 10.0533, 10, []],
        ['Mbouda', null, 'west', 5.6274, 10.2547, 10, []],
        ['Bangangte', 'Bangangté', 'west', 5.1396, 10.5235, 10, ['bangante']],
        ['Foumban', null, 'west', 5.7282, 10.8972, 10, ['fumban']],
        ['Bafang', null, 'west', 5.1587, 10.1797, 10, []],
        ['Baham', null, 'west', 5.3346, 10.3684, 8, []],
        ['Bandjoun', null, 'west', 5.3749, 10.4122, 8, []],
        ['Foumbot', null, 'west', 5.5109, 10.6381, 8, []],
        ['Bazou', null, 'west', 5.0628, 10.4687, 8, []],
        ['Ngaoundere', 'Ngaoundéré', 'adamawa', 7.3212, 13.5878, 12, ['ndere']],
        ['Meiganga', null, 'adamawa', 6.5172, 14.2948, 10, []],
        ['Tibati', null, 'adamawa', 6.4659, 12.6251, 10, []],
        ['Banyo', null, 'adamawa', 6.7485, 11.8046, 10, []],
        ['Tignere', 'Tignère', 'adamawa', 7.3732, 12.6529, 10, []],
        ['Garoua', null, 'north', 9.3071, 13.3935, 15, ['garua']],
        ['Guider', null, 'north', 9.9303, 13.9468, 10, []],
        ['Poli', null, 'north', 8.4764, 13.2424, 10, []],
        ['Tchollire', 'Tcholliré', 'north', 8.4033, 14.1675, 10, []],
        ['Pitoa', null, 'north', 9.3861, 13.5011, 8, []],
        ['Maroua', null, 'far_north', 10.6033, 14.3282, 12, []],
        ['Kousseri', 'Kousséri', 'far_north', 12.0831, 15.0191, 10, []],
        ['Mokolo', null, 'far_north', 10.741, 13.7987, 10, []],
        ['Yagoua', null, 'far_north', 10.3444, 15.2266, 10, []],
        ['Mora', null, 'far_north', 11.0484, 14.1343, 10, []],
        ['Kaele', 'Kaélé', 'far_north', 10.1096, 14.4461, 10, []],
        ['Bertoua', null, 'east', 4.5776, 13.6844, 10, []],
        ['Batouri', null, 'east', 4.4356, 14.3647, 10, []],
        ['Abong-Mbang', null, 'east', 3.9884, 13.1717, 10, ['abong mbang']],
        ['Yokadouma', null, 'east', 3.5153, 15.051, 10, []],
        ['Belabo', 'Bélabo', 'east', 4.9203, 13.291, 8, []],
        ['Ebolowa', null, 'south', 2.9194, 11.1517, 10, []],
        ['Kribi', null, 'south', 2.9434, 9.9127, 12, []],
        ['Sangmelima', 'Sangmélima', 'south', 2.9362, 11.9756, 10, []],
        ['Ambam', null, 'south', 2.3851, 11.2669, 10, []],
        ['Kye-Ossi', 'Kyé-Ossi', 'south', 2.1853, 11.3373, 8, ['kyeossi']],
        ['Campo', null, 'south', 2.378, 9.8299, 8, []],
        ['Lolodorf', null, 'south', 3.2341, 10.728, 8, []],
    ];

    /** Adds the missing cities and gives each its ride area, when one is already drawn around it. @return string[] names added */
    public static function seed(): array
    {
        $added = [];
        foreach (self::TOWNS as $i => $town) {
            [$name, $fr, $region, $lat, $lng, $reach, $aliases] = $town;
            if (City::where('slug', Str::slug($name))->exists()) {
                continue;
            }
            City::create(['name' => $name, 'name_fr' => $fr, 'slug' => Str::slug($name), 'aliases' => $aliases, 'region' => $region,
                'latitude' => $lat, 'longitude' => $lng, 'reach_km' => $reach, 'status' => City::LISTED, 'sort' => $i]);
            $added[] = $name;
        }
        foreach (self::TOWNS as $town) {
            if (isset($town[7]) && in_array($town[0], $added, true)) {
                City::where('slug', Str::slug($town[0]))->update(['parent_id' => City::where('slug', $town[7])->value('id')]);
            }
        }
        Cities::forget();
        // A ride area already in service belongs to the city standing in it, and that city is open.
        foreach (Zone::where('is_active', 1)->pluck('id') as $zoneId) {
            if (City::where('zone_id', $zoneId)->exists()) {
                continue;
            }
            $inside = City::whereNull('parent_id')->whereNull('zone_id')->orderBy('sort')->get()
                ->first(fn($c) => (Cities::zoneAt($c->latitude, $c->longitude)['id'] ?? null) === (string)$zoneId);
            $inside?->update(['zone_id' => $zoneId, 'status' => City::OPEN, 'opened_at' => now()]);
        }
        Cities::forget();
        return $added;
    }
}
