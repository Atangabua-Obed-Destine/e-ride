<?php

namespace Modules\UserManagement\Lib;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Test accounts (training and the closed test). Their trips, fees and orders never count in
 * E-Ride's earning reports or the revenue share statement.
 */
class TestAccounts
{
    protected static ?array $ids = null;

    /** Ids of every test account (customers and drivers). */
    public static function ids(): array
    {
        if (self::$ids === null) {
            self::$ids = Schema::hasColumn('users', 'is_test_account')
                ? DB::table('users')->where('is_test_account', 1)->pluck('id')->map(fn($id) => (string)$id)->all()
                : [];
        }
        return self::$ids;
    }

    public static function forget(): void
    {
        self::$ids = null;
    }

    public static function set(string $userId, bool $test): void
    {
        DB::table('users')->where('id', $userId)->update(['is_test_account' => $test ? 1 : 0, 'updated_at' => now()]);
        self::forget();
    }
}
