<?php

namespace Modules\UserManagement\Lib;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\BusinessManagement\Lib\PolicyPages;

/**
 * Yes to the terms, and yes or no to offers and news. The terms are asked once they are published
 * (Business Pages); offers are always a separate, free choice. An older app does not send the
 * answers: the person is then asked when the new app opens.
 */
class Consents
{
    public const TERMS = 'terms';
    public const OFFERS = 'offers';

    /** The terms that are published now; null when there are none. */
    public static function version(): ?string
    {
        return PolicyPages::version('terms_and_conditions');
    }

    public static function asked(): bool
    {
        return self::version() !== null;
    }

    /** Signing up with the box shown and not ticked. */
    public static function refused(Request $request): bool
    {
        return self::asked() && $request->has('terms_ok') && !$request->boolean('terms_ok');
    }

    /** The answers of the sign-up form, once the account exists. */
    public static function fromSignUp(?string $userId, Request $request, string $source): void
    {
        if ($userId) {
            self::save($userId, $request->has('terms_ok') ? $request->boolean('terms_ok') : null, $request->has('offers_ok') ? $request->boolean('offers_ok') : null, $source);
        }
    }

    /** null: not asked. A no to the terms is not kept: there is no account without them. */
    public static function save(string $userId, ?bool $terms, ?bool $offers, string $source): void
    {
        $version = self::version();
        if ($terms && $version !== null) {
            self::row($userId, self::TERMS, true, $version, $source);
        }
        if ($offers !== null) {
            self::row($userId, self::OFFERS, $offers, null, $source);
            DB::table('users')->where('id', $userId)->update(['offers_ok' => $offers]);
        }
    }

    /** The day they agreed, whatever the version: a change of the terms is announced, not asked again. */
    public static function agreedOn(string $userId): ?object
    {
        return DB::table('user_consents')->where('user_id', $userId)->where('kind', self::TERMS)->where('given', 1)->latest('id')->first();
    }

    public static function stillToAsk(string $userId): bool
    {
        return self::asked() && !self::agreedOn($userId);
    }

    private static function row(string $userId, string $kind, bool $given, ?string $version, string $source): void
    {
        DB::table('user_consents')->insert(['user_id' => $userId, 'kind' => $kind, 'given' => $given, 'version' => $version, 'source' => mb_substr($source, 0, 20), 'created_at' => now()]);
    }
}
