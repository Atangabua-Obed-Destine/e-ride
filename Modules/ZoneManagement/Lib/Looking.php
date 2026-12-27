<?php

namespace Modules\ZoneManagement\Lib;

/**
 * "I am in Bamenda and want to see Douala": looking at another city before going there. The person's
 * own city, pickup, rides and food do not change. ?city=ID says which; the same city, one we do not
 * know, or a switch turned off in the admin: as if nothing was asked, so nothing can break on it.
 */
class Looking
{
    /** What can be looked at elsewhere, each with its own switch in the admin. */
    public const WHAT = ['explore', 'homes', 'jobs', 'food'];
    public const SETTINGS = 'city_settings';

    private function __construct(public readonly array $city, public readonly ?array $home)
    {
    }

    public static function allowed(string $what): bool
    {
        return (string)(businessConfig('look_' . $what, self::SETTINGS)?->value ?? '1') === '1';
    }

    /** @return array<string, bool> for the app: which "other city" buttons it shows */
    public static function switches(): array
    {
        return collect(self::WHAT)->mapWithKeys(fn($w) => [$w => self::allowed($w)])->all();
    }

    /** The city named in ?city=, whatever was typed there. */
    public static function asked($request): ?array
    {
        $id = $request->input('city');
        return is_scalar($id) && ctype_digit((string)$id) && strlen((string)$id) < 10 ? Cities::get((string)$id) : null;
    }

    /** The other city this request looks at; null: the person's own. */
    public static function from($request, string $what, $lat = null, $lng = null): ?self
    {
        $city = self::asked($request);
        if (!$city || !self::allowed($what)) {
            return null;
        }
        $home = Cities::forRequest($request, $lat, $lng);
        if (($home && $home['area_id'] === $city['area_id']) || (in_array($what, CitySettings::SERVICES, true) && !CitySettings::on($what, $city, true))) {
            return null;
        }
        return new self($city, $home);
    }

    public function answer(): array
    {
        return ['away' => true, 'city' => RideArea::city($this->city), 'home' => RideArea::city($this->home)];
    }

    /** Buses that go there from the person's city, and back: how many in the coming days, and the next. */
    public function travel(): ?array
    {
        return $this->home ? RideArea::buses($this->home, $this->city) : null;
    }
}
