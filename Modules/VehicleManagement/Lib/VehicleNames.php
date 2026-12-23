<?php

namespace Modules\VehicleManagement\Lib;

use Illuminate\Support\Facades\Lang;

/**
 * A vehicle type's name in the reader's language. The admin types it once ("Normal Bike");
 * the French comes from resources/lang/fr/lang.php when it is there, else the name stays as typed.
 */
final class VehicleNames
{
    public static function of(?string $name): ?string
    {
        $locale = app()->getLocale();
        if ($locale === 'en' || blank($name)) {
            return $name;
        }
        $key = 'lang.' . trim($name);
        $found = Lang::hasForLocale($key, $locale) ? Lang::get($key, [], $locale) : $name;
        return is_string($found) ? $found : $name;
    }
}
