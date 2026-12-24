<?php

namespace Modules\UserManagement\Lib;

use Illuminate\Support\Facades\Auth;

/**
 * Who may read a person's private details in the apps' answers: that person, and E-Ride's staff.
 * A driver and a customer who meet on a trip get what the trip needs (name, photo, phone, car,
 * rating, position), never the other one's email, birth date, ID, papers, wallet or earnings.
 */
class PersonCard
{
    public static function mayReadAll(?string $personId): bool
    {
        if ($personId && Auth::guard('api')->id() === $personId) {
            return true;
        }
        $staff = Auth::guard('web')->user();
        return $staff && in_array($staff->user_type, ADMIN_USER_TYPES, true);
    }

    /** The answer without what is private: the keys stay, so every app version still reads it. */
    public static function hide(array $answer, array $empty, array $lists = [], array $zero = []): array
    {
        foreach ($empty as $key) {
            array_key_exists($key, $answer) && $answer[$key] = null;
        }
        foreach ($lists as $key) {
            array_key_exists($key, $answer) && $answer[$key] = [];
        }
        foreach ($zero as $key) {
            array_key_exists($key, $answer) && $answer[$key] = 0;
        }
        return $answer;
    }
}
