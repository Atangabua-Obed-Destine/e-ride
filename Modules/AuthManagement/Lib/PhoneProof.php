<?php

namespace Modules\AuthManagement\Lib;

use Illuminate\Support\Facades\Cache;

/**
 * "This phone number was just proved with a code." Set when a code is checked
 * (SMS or Firebase), kept 10 minutes, and asked for before anything a stranger must
 * not do with only a phone number: a new password, taking over an account opened by
 * code, an account marked as verified. Per app side: a driver's proof is not a customer's.
 */
class PhoneProof
{
    private const MINUTES = 10;

    public static function mark($request): void
    {
        Cache::put(self::key($request, (string)$request->phone_or_email), 1, now()->addMinutes(self::MINUTES));
    }

    public static function has($request, ?string $phone = null): bool
    {
        return Cache::has(self::key($request, $phone ?? (string)$request->phone_or_email));
    }

    /** Works once. */
    public static function forget($request, ?string $phone = null): void
    {
        Cache::forget(self::key($request, $phone ?? (string)$request->phone_or_email));
    }

    private static function key($request, string $phone): string
    {
        $side = str_contains((string)$request->route()?->getPrefix(), 'driver') ? 'driver' : 'customer';
        return 'phone_proof:' . $side . ':' . preg_replace('/\D/', '', $phone);
    }
}
