<?php

namespace Modules\ZoneManagement\Service;

use App\Lib\AfterAnswer;
use Illuminate\Support\Facades\DB;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;
use Modules\ZoneManagement\Lib\CitySettings;
use Modules\ZoneManagement\Lib\CityCounts;
use Modules\ZoneManagement\Lib\Looking;
use Modules\ZoneManagement\Lib\RideArea;

/** What the apps know of the person's city, and "tell me when E-Ride opens here". */
class CityService
{
    /** Everything an app needs about where the person is. $city null: in no city we know. */
    public function describe(?array $city, $user, string $lang = 'en', ?float $lat = null, ?float $lng = null): array
    {
        $area = Cities::area($city);
        $tester = RideArea::tester($user);
        $open = $area && ($area['status'] === City::OPEN || ($tester && $area['zone_id'] && $area['status'] !== City::LISTED));
        $nearest = $open || $lat === null || $lng === null ? null : (Cities::near($lat, $lng, fn($c) => $c['area_id'] === $c['id'] && $c['status'] === City::OPEN)[0] ?? null);
        return [
            'city' => RideArea::city($city),
            'open' => (bool)$open,
            'status' => $area['status'] ?? 'unknown',
            // Set only where rides work: the zoneId the app sends.
            'zone_id' => $open ? $area['zone_id'] : null,
            'services' => CitySettings::services($city, $tester),
            // Which services may be looked at in another city.
            // Food for somebody elsewhere: only when shops deliver in another city.
            'look' => array_merge(Looking::switches(), ['food' => Looking::allowed('food') && CityCounts::elsewhere('food', $city, $tester)]),
            'label' => \Modules\PlaceManagement\Lib\PlaceSettings::label($city, $lang),
            'support_phone' => CitySettings::get('support_phone', $city, businessConfig('business_support_phone')?->value),
            'support_whatsapp' => CitySettings::get('support_whatsapp', $city),
            'waiting' => $area && $user && DB::table('city_waitlist')->where('city_id', $area['id'])->where('user_id', $user->id)->exists(),
            'nearest_open' => $nearest ? RideArea::city($nearest) + ['km' => (int)round(Cities::km($lat, $lng, $nearest['lat'], $nearest['lng']))] : null,
            'open_cities' => array_map(fn($c) => ['id' => $c['id'], 'name' => Cities::label($c, $lang)], Cities::open()),
        ];
    }

    /** On the list of this city (its main city), or off it. */
    public function wait(array $city, $user, bool $on): bool
    {
        $id = $city['area_id'];
        if (!$on) {
            DB::table('city_waitlist')->where('city_id', $id)->where('user_id', $user->id)->delete();
            return false;
        }
        DB::table('city_waitlist')->updateOrInsert(['city_id' => $id, 'user_id' => $user->id],
            ['role' => $user->user_type === DRIVER ? 'driver' : 'customer', 'told_at' => null, 'updated_at' => now(), 'created_at' => now()]);
        return true;
    }

    /** The city opens: everybody who waited is told, once. */
    public function announceOpening(City $city): void
    {
        AfterAnswer::run(function () use ($city) {
            $area = Cities::area(Cities::get($city->id));
            if (!$area || $area['status'] !== City::OPEN) {
                return;
            }
            DB::table('city_waitlist')->where('city_id', $area['id'])->whereNull('told_at')->orderBy('id')->chunkById(200, function ($rows) use ($area) {
                DB::table('city_waitlist')->whereIn('id', $rows->pluck('id'))->update(['told_at' => now()]);
                CityBroadcast::people(DB::table('users')->whereIn('id', $rows->pluck('user_id')), fn($lang, $type) => [
                    translate(key: 'E-Ride is open in {city}', replace: ['city' => Cities::label($area, (string)$lang)], locale: $lang),
                    $type === DRIVER ? translate(key: 'Go online: the first requests are yours.', locale: $lang)
                        : translate(key: 'Book your first ride now, or order something to eat.', locale: $lang),
                ], 'city_open');
            });
        });
    }
}
