<?php

namespace Modules\ZoneManagement\Lib;

/** Sentences for public pages that name the city they are about, or the cities E-Ride is open in. */
class CityWords
{
    /** "Rides in Bamenda, now or booked ahead" for a shop in Bamenda; where E-Ride is not open yet: the open cities. */
    public static function rides(int|string|null $cityId, string $lang, ?string $tail = null): string
    {
        $list = self::places($cityId, $lang);
        $tail ??= $lang === 'fr' ? 'tout de suite ou programmées' : 'now or booked ahead';
        return $lang === 'fr' ? "Des courses à $list, $tail" : "Rides in $list, $tail";
    }

    /** This city when rides run there, else the open cities: "Bamenda and Buea". */
    public static function places(int|string|null $cityId, string $lang, int $max = 3): string
    {
        $city = Cities::get($cityId);
        $names = $city && CitySettings::on('ride', $city) ? [Cities::label($city, $lang)] : array_map(fn($c) => Cities::label($c, $lang), array_slice(Cities::open(), 0, $max));
        $names = $names ?: ['Bamenda'];
        $last = array_pop($names);
        return $names ? implode(', ', $names) . ($lang === 'fr' ? ' et ' : ' and ') . $last : $last;
    }
}
