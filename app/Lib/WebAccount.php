<?php

namespace App\Lib;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Service\Interfaces\CustomerServiceInterface;
use Throwable;

/**
 * Signing in to a website with the E-Ride customer account (phone and password, the same as the
 * app, with the app's rules for wrong passwords), and creating that account from a website.
 * Used by the Market shop websites; the bus website has the same rules in its own controller.
 */
class WebAccount
{
    /**
     * The customer (or driver) for this phone and password, or why not: ['wrong_login'], ['otp_user'],
     * ['inactive'] or ['blocked', minutes].
     */
    public static function check(string $phoneTyped, string $password, string $type = CUSTOMER): User|array
    {
        $phone = self::normalizePhone($phoneTyped);
        $user = $phone ? User::where('phone', $phone)->where('user_type', $type)->first() : null;
        if (!$user) {
            return ['wrong_login'];
        }
        if ($user->logged_in_via !== 'manual' && !$user->password) {
            return ['otp_user'];
        }
        $limit = (int)(businessConfig('maximum_login_hit')?->value ?? 5);
        $blockSeconds = (int)(businessConfig('temporary_login_block_time')?->value ?? 60);
        if ($user->is_temp_blocked) {
            $passed = $user->blocked_at ? Carbon::parse($user->blocked_at)->diffInSeconds(now(), true) : $blockSeconds + 1;
            if ($passed <= $blockSeconds) {
                return ['blocked', max(1, (int)ceil(($blockSeconds - $passed) / 60))];
            }
            $user->forceFill(['failed_attempt' => 0, 'is_temp_blocked' => 0, 'blocked_at' => null])->save();
        }
        if (!$user->password || !Hash::check($password, $user->password)) {
            $user->failed_attempt += 1;
            if ($user->failed_attempt >= $limit) {
                $user->is_temp_blocked = 1;
                $user->blocked_at = now();
            }
            $user->save();
            return ['wrong_login'];
        }
        if (!$user->is_active) {
            return ['inactive'];
        }
        if ($user->failed_attempt) {
            $user->forceFill(['failed_attempt' => 0])->save();
        }
        return $user->fresh() ?? $user;
    }

    /** A new customer account, or why not: 'phone_invalid' or 'phone_taken' / 'otp_user' (the number has one) / 'account_closed'. */
    public static function create(string $name, string $phoneTyped, string $password, string $lang): User|string
    {
        $phone = self::normalizePhone($phoneTyped);
        if (!$phone) {
            return 'phone_invalid';
        }
        if ($existing = User::where('phone', $phone)->first()) {
            return $existing->logged_in_via === 'otp' && !$existing->password ? 'otp_user' : 'phone_taken';
        }
        if (User::onlyTrashed()->where('phone', $phone)->exists()) {
            return 'account_closed';
        }
        $name = trim(preg_replace('/\s+/', ' ', $name));
        $parts = explode(' ', $name, 2);
        try {
            $user = app(CustomerServiceInterface::class)->create([
                'first_name' => $parts[0],
                'last_name' => $parts[1] ?? '',
                'phone' => $phone,
                'password' => $password,
                'current_language_key' => $lang,
            ]);
        } catch (Throwable $e) {
            // Two sign-ups with the same number at once: the database keeps one.
            Log::info('Website sign-up refused', ['error' => $e->getMessage()]);
            return 'phone_taken';
        }
        return $user?->fresh() ?? 'phone_taken';
    }

    /** "6 77 12 34 56", "677123456", "237677123456", "+237 677..." to "+237677123456"; null when it is not a number. */
    public static function normalizePhone(string $input): ?string
    {
        $input = trim($input);
        $digits = preg_replace('/\D+/', '', $input);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
            $input = '+' . $digits;
        }
        if (strlen($digits) === 9 && in_array($digits[0], ['6', '2'], true)) {
            return '+237' . $digits;
        }
        if (strlen($digits) === 12 && str_starts_with($digits, '237')) {
            return '+' . $digits;
        }
        if (str_starts_with($input, '+') && strlen($digits) >= 8 && strlen($digits) <= 15) {
            return '+' . $digits;
        }
        return null;
    }
}
