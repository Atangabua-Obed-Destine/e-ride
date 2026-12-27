<?php
/*
 * However an account is made, it has a level; and the lists that read it answer without one, also
 * where E-Ride does not run rides. Rolled back. php tests/Accounts/first_level_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Modules\UserManagement\Entities\User;

run(function () {
    foreach (['customer', 'driver'] as $type) {
        $user = User::forceCreate(['first_name' => 'No', 'last_name' => 'Level', 'email' => "no-level-$type@test.invalid", 'phone' => '+2376' . random_int(10000000, 99999999),
            'password' => bcrypt('first-password'), 'user_type' => $type, 'is_active' => 1]);
        $user = User::where('email', "no-level-$type@test.invalid")->first();
        check("a new $type starts at the first level", $user?->level !== null && $user->level->user_type === $type);
    }
    $customer = person('Without Level');
    User::whereKey($customer->id)->update(['user_level_id' => null]);
    $customer = $customer->fresh();
    foreach (['/api/customer/coupon/list', '/api/customer/discount/list'] as $list) {
        foreach (['Bamenda' => [5.9614, 10.1517], 'Douala' => [4.05, 9.7]] as $city => [$lat, $lng]) {
            [$status, $body] = api('GET', "$list?limit=10&offset=1&lat=$lat&lng=$lng", [], $customer);
            check("$list answers in $city", $status === 200 && ($body['response_code'] ?? '') === 'default_200', [$status, $body]);
        }
    }
});
