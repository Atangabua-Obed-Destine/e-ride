<?php
/*
 * Hotels, pharmacies, hospitals and sights brought from OpenStreetMap for Explore: nobody sees
 * them before E-Ride says yes, nothing is brought twice, and nonsense in the map breaks nothing.
 * Rolled back; the map is faked. Run from anywhere: php tests/Cities/map_places_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\PlaceManagement\Entities\Place;
use Modules\PlaceManagement\Service\OpenMapImport;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CityList;

const HERE = ['lat' => 5.96, 'lng' => 10.15];           // Bamenda
const DOUALA = ['lat' => 4.048, 'lng' => 9.70];

run(function () {
    $map = [];
    $down = false;
    Http::fake(function ($request) use (&$map, &$down) {
        if (str_contains($request->url(), 'overpass')) {
            return $down ? Http::response('busy', 504) : Http::response(['elements' => $map], 200);
        }
        return Http::response(str_contains($request->url(), 'places.googleapis') ? ['places' => []] : ['name' => 'x', 'access_token' => 't', 'expires_in' => 3600], 200);
    });
    onlyTestZones();
    DB::table('cities')->delete();
    DB::table('places')->delete();
    DB::table('business_settings')->updateOrInsert(['key_name' => 'stay_status', 'settings_type' => PLACE_SETTINGS], ['value' => '"1"']);
    \App\Lib\BusinessSettingCache::flush();
    testZone('Bamenda', 5.96, 10.155, 14);
    CityList::seed();
    $id = fn(string $slug) => (int)City::where('slug', $slug)->value('id');
    $rider = person('Rider');
    $names = fn($rows, $key = 'name') => collect($rows)->pluck($key)->values()->all();
    $dla = ['city' => $id('douala'), 'latitude' => HERE['lat'], 'longitude' => HERE['lng']];
    $own = fn(string $name, array $at) => Place::create(['name' => $name, 'category' => 'hotel', 'explore_category' => 'stay', 'address' => $name, 'latitude' => $at['lat'], 'longitude' => $at['lng'], 'is_active' => 1])->fresh();
    $bHotel = $own('Hotel Bamenda', HERE);
    $own('Hotel Douala', DOUALA);
    $stay = fn() => api('GET', '/api/customer/explore/stay', $dla, $rider)[1]['data'];
    $seen = fn() => $names(array_merge($stay()['verified'], $stay()['nearby']));

    $e = fn(int $ref, string $name, array $tags, array $at = DOUALA, string $type = 'node') => ['type' => $type, 'id' => $ref, 'tags' => ['name' => $name] + $tags]
        + ($type === 'node' ? ['lat' => $at['lat'], 'lon' => $at['lng']] : ['center' => ['lat' => $at['lat'], 'lon' => $at['lng']]]);
    $map = [
        $e(1, 'Hotel Akwa Palace', ['tourism' => 'hotel', 'amenity' => 'restaurant', 'phone' => '+237 233 42 26 01; +237 699 00 00 00', 'website' => 'https://akwa.example', 'addr:street' => 'Boulevard de la Liberte']),
        $e(2, 'Akwa Palace Hotel', ['tourism' => 'hotel'], ['lat' => 4.0485, 'lng' => 9.7003], 'way'),
        $e(3, 'Hotel Douala', ['tourism' => 'hotel'], ['lat' => 4.0482, 'lng' => 9.7001]),
        $e(4, 'Pharmacie', ['amenity' => 'pharmacy']),
        $e(5, 'Pharmacie du Rond Point', ['amenity' => 'pharmacy', 'phone' => str_repeat('9', 60)]),
        $e(6, 'Hopital Laquintinie', ['amenity' => 'hospital'], DOUALA, 'way'),
        $e(7, 'Old Motel', ['tourism' => 'motel', 'disused' => 'yes']),
        $e(8, 'Hotel in Bamenda', ['tourism' => 'hotel'], HERE),
        $e(9, 'Some School', ['amenity' => 'school']),
        $e(10, '###', ['tourism' => 'hotel']),
        $e(11, 'La Nouvelle Liberte', ['historic' => 'monument', 'website' => 'javascript:alert(1)']),
        ['type' => 'relation', 'id' => 12, 'tags' => ['name' => 'No position', 'tourism' => 'hotel']],
        ['type' => 'node', 'id' => 14, 'lat' => 4.05, 'lon' => 9.7],
        $e(13, 'Auberge <b>Sawa</b>', ['tourism' => 'guest_house']),
    ];
    $import = app(OpenMapImport::class);
    $draw = fn(string $slug = 'douala') => $import->draw(Cities::get($id($slug)));
    $done = $draw();
    $waiting = fn() => $names(Place::where('check_state', 'waiting')->orderBy('name')->get());
    check('hotels, a pharmacy, a hospital, a monument', $done['error'] === null && $done['added'] == ['stay' => 2, 'pharmacy' => 1, 'health' => 1, 'visit' => 1], $done);
    check('known, twice, nameless, closed or elsewhere: left out', $waiting() === ['Auberge <b>Sawa</b>', 'Hopital Laquintinie', 'Hotel Akwa Palace', 'La Nouvelle Liberte', 'Pharmacie du Rond Point'], $waiting());
    $of = fn(string $ref) => Place::where('map_ref', $ref)->first();
    $akwa = $of('n1');
    check('a phone that fits, its website, address and city', $akwa->phone === '+237 233 42 26 01' && $akwa->website === 'https://akwa.example' && $akwa->explore_category === 'stay' && str_contains($akwa->address, 'Boulevard') && (int)$akwa->city_id === $id('douala'), $akwa->toArray());
    check('a wrong phone or website is left empty', $of('n5')->phone === null && $of('n11')->website === null);
    check('customers do not see them before E-Ride says yes', $seen() === ['Hotel Douala'], $seen());
    [$code] = api('GET', '/api/customer/places/' . $akwa->id . '/guide', $dla, $rider);
    check('not even by their address', $code === 404, $code);
    [, $b] = api('GET', '/api/customer/cities', ['for' => 'explore'] + HERE, $rider);
    check('nor in the numbers', collect($b['data']['cities'])->firstWhere('name', 'Douala')['items'] === 1);
    check('brought again: nothing twice', $draw()['added'] === [] && count($waiting()) === 5);

    /* ---------------------------------------------------------------- the check, in the admin */
    $boss = person('Head Office', 'super-admin');
    [$code, $html] = admin('GET', '/admin/places/from-map', ['city' => $id('douala')], $boss);
    check('the page shows what waits, and names the map', $code === 200 && str_contains($html, 'Hotel Akwa Palace') && str_contains($html, 'OpenStreetMap contributors'), $code);
    check('a name with code in it is only text', !str_contains($html, '<b>Sawa</b>'));
    [$code, $html] = admin('GET', '/admin/places', [], $boss);
    check('the verified list is not flooded with them', $code === 200 && !str_contains($html, 'Hotel Akwa Palace') && str_contains($html, 'Hotel Bamenda'), $code);
    foreach (['city' => 'abc', 'state' => 'x', 'kind' => 'zzz', 'search' => "%' OR 1=1"] as $k => $v) {
        [$code] = admin('GET', '/admin/places/from-map', [$k => $v], $boss);
        check("nonsense in $k: still a page", $code === 200, $code);
    }
    $sawa = $of('n13');
    $hosp = $of('w6');
    [$code] = admin('POST', '/admin/places/from-map', ['decision' => 'show', 'chosen' => json_encode([$akwa->id, $sawa->id, $bHotel->id, 'x', ['y']]), 'names' => json_encode([$sawa->id => ' Auberge   Sawa <script>'])], $boss);
    check('two shown, a name corrected', $code < 400 && $akwa->fresh()->is_active && $akwa->fresh()->check_state === null && $sawa->fresh()->name === 'Auberge Sawa', [$code, $sawa->fresh()->name]);
    $card = collect($stay()['nearby'])->firstWhere('name', 'Hotel Akwa Palace');
    check('now customers see it, not as Verified', ($card['source'] ?? null) === 'map' && !in_array('Hotel Akwa Palace', $names($stay()['verified']), true), $card);
    admin('POST', '/admin/places/from-map', ['decision' => 'refuse', 'chosen' => json_encode([$hosp->id])], $boss);
    $draw();
    check('refused: gone, and never brought again', $hosp->fresh()->check_state === 'refused' && !$hosp->fresh()->is_active && Place::where('name', 'Hopital Laquintinie')->count() === 1);
    [$code, $html] = admin('GET', '/admin/places/from-map', ['city' => $id('douala'), 'state' => 'refused'], $boss);
    check('refused ones can be found again', $code === 200 && str_contains($html, 'Hopital Laquintinie'), $code);
    admin('POST', '/admin/places/from-map', ['decision' => 'wait', 'chosen' => json_encode([$hosp->id])], $boss);
    check('and put back to check', $hosp->fresh()->check_state === 'waiting');
    [$code] = admin('DELETE', '/admin/places/' . $akwa->id, [], $boss);
    $draw();
    check('removed: not brought again either', Place::where('name', 'Hotel Akwa Palace')->count() === 0, $code);
    [$code] = admin('POST', '/admin/places/from-map', ['decision' => 'show', 'chosen' => 'not json'], $boss);
    [$code2] = admin('POST', '/admin/places/from-map', ['decision' => 'show', 'chosen' => '[]'], $boss);
    [$code3] = admin('POST', '/admin/places/from-map', ['decision' => 'show', 'chosen' => '"text"'], $boss);
    check('nothing ticked, or rubbish: no error page', $code < 500 && $code2 < 500 && $code3 < 500, [$code, $code2, $code3]);
    [$code] = admin('GET', '/admin/places/from-map', [], $rider);
    check('a customer cannot open the page', $code !== 200, $code);

    /* ---------------------------------------------------------------- with the landmarks import, and without the map */
    $list = $import->find(Cities::get($id('douala')), true)['list'];
    $row = collect($list)->firstWhere('ref', 'w6');
    check('a hospital waiting here can be ticked with the landmarks', $row && !$row['known_place'], $row);
    $import->add(Cities::get($id('douala')), ['w6']);
    check('ticking it there says yes to it, once', $hosp->fresh()->is_active && $hosp->fresh()->check_state === null && Place::where('name', 'Hopital Laquintinie')->count() === 1);
    $down = true;
    $r = $draw('garoua');
    check('the map does not answer: said so, nothing broken', $r['added'] === [] && $r['error'] !== null, $r);
    [$code] = admin('POST', '/admin/places/from-map/draw', ['city' => $id('garoua')], $boss);
    check('the same from the page', $code < 500, $code);
    [$code] = admin('POST', '/admin/places/from-map/draw', ['city' => 999999], $boss);
    check('no such city: 404', $code === 404, $code);
});
