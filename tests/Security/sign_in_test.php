<?php
/*
 * Signing in, codes and new passwords in live mode: only somebody holding the phone gets in.
 * Rolled back; no SMS leaves the machine. Run from anywhere: php tests/Security/sign_in_test.php
 */
$live = true;
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Modules\UserManagement\Entities\User;

run(function () {
    $sms = DB::table('settings')->where('settings_type', SMS_CONFIG);
    $off = function () use ($sms) {
        foreach ((clone $sms)->get() as $row) {
            DB::table('settings')->where('id', $row->id)->update(['is_active' => 0, 'live_values' => json_encode(['status' => 0] + (array)json_decode($row->live_values, true))]);
        }
    };
    $off();
    Http::preventStrayRequests();
    $victim = person('Victim Rider');
    $phone = $victim->phone;
    $reset = fn(string $side = 'customer') => api('POST', "/api/$side/auth/reset-password", ['phone_or_email' => $phone, 'password' => 'attacker-pass']);

    // No code at all.
    [$code, $body] = $reset();
    check('a new password without a code is refused', $code === 403 && ($body['response_code'] ?? '') === 'phone_not_proved_403', [$code, $body]);
    check('the password did not change', Hash::check('first-password', User::find($victim->id)->password));

    // No SMS provider: no code exists, 000000 opens nothing, and nobody is told a code is coming.
    [$code, $body] = api('POST', '/api/customer/auth/forget-password', ['phone_or_email' => $phone]);
    check('no SMS provider: "forgot password" says so', $code === 403 && ($body['response_code'] ?? '') === 'code_not_sent_403', [$code, $body]);
    check('no code was kept', DB::table('otp_verifications')->where('phone_or_email', $phone)->doesntExist());
    [$code] = api('POST', '/api/customer/auth/otp-verification', ['phone_or_email' => $phone, 'otp' => '000000']);
    check('000000 does not sign anybody in', $code === 403, $code);
    [$code] = api('POST', '/api/customer/auth/send-otp', ['phone_or_email' => $phone]);
    check('send-otp without a provider is refused', $code === 403, $code);

    // With a provider that works: a real code, once, for that number only.
    // The provider itself is not under test: keep a code as if it had been delivered.
    $deliver = function (string $number) {
        DB::table('otp_verifications')->where('phone_or_email', $number)->delete();
        \Modules\UserManagement\Entities\OtpVerification::create(['phone_or_email' => $number, 'otp' => '482913', 'expires_at' => now()->addMinutes(3)]);
    };
    $deliver($phone);
    [$code] = api('POST', '/api/customer/auth/otp-verification', ['phone_or_email' => $phone, 'otp' => '111111']);
    check('a wrong code is refused', $code === 403, $code);
    [$code] = $reset();
    check('a wrong code does not allow a new password', $code === 403, $code);
    [$code, $body] = api('POST', '/api/customer/auth/otp-verification', ['phone_or_email' => $phone, 'otp' => '482913']);
    check('the right code signs in', $code === 200 && !empty($body['data']['token']), [$code, $body]);
    [$code] = $reset('driver');
    check("a customer's code changes nothing on the driver side", $code === 403, $code);
    $other = person('Other Rider');
    [$code] = api('POST', '/api/customer/auth/reset-password', ['phone_or_email' => $other->phone, 'password' => 'attacker-pass']);
    check("one's own code does not reset somebody else", $code === 403, $code);
    [$code, $body] = api('POST', '/api/customer/auth/reset-password', ['phone_or_email' => $phone, 'password' => 'my-new-password']);
    check('after the right code the new password is saved', $code === 200 && Hash::check('my-new-password', User::find($victim->id)->password), [$code, $body]);
    [$code] = $reset();
    check('and only once', $code === 403 && Hash::check('my-new-password', User::find($victim->id)->password), $code);

    // Firebase codes: the number Google proved must be the number asked for.
    $google = fn(array $answer, int $status = 200) => Http::swap(new Illuminate\Http\Client\Factory()) || Http::fake(['identitytoolkit.googleapis.com/*' => Http::response($answer, $status)]);
    $verify = fn(string $number) => api('POST', '/api/customer/auth/firebase-otp-verification', ['session_info' => 's', 'code' => '123456', 'phone_or_email' => $number]);
    $google(['phoneNumber' => '+237699999999', 'idToken' => 'x']);
    [$code] = $verify($other->phone);
    check("a code received on one's own phone does not open another account", $code === 403, $code);
    $google([], 500);
    [$code] = $verify($other->phone);
    check('Google down: nobody is signed in', $code === 403, $code);
    $google(['error' => ['message' => 'INVALID_CODE']], 400);
    [$code] = $verify($other->phone);
    check('a wrong Firebase code is refused', $code === 403, $code);
    $google(['phoneNumber' => $other->phone, 'idToken' => 'x']);
    [$code, $body] = $verify($other->phone);
    check('the right Firebase code signs in', $code === 200 && !empty($body['data']['token']), [$code, $body]);

    // An account marked as verified needs the proof too.
    $new = '+2376' . random_int(10000000, 99999999);
    [$code, $body] = api('POST', '/api/customer/auth/registration-from-otp', ['first_name' => 'A', 'phone' => $new]);
    check('an account "by code" without a code is refused', $code === 403 && ($body['response_code'] ?? '') === 'phone_not_proved_403', [$code, $body]);

    // Signing in.
    $driver = person('Working Driver', 'driver');
    $token = $driver->createToken('DriverAccess');
    [$code] = api('POST', '/api/driver/auth/login', ['phone_or_email' => $driver->phone, 'password' => 'wrong-password']);
    check('a wrong password does not sign the driver out', $code === 403 && !$token->token->fresh()->revoked, $code);
    [$code, $body] = api('POST', '/api/driver/auth/login', ['phone_or_email' => $driver->phone, 'password' => 'first-password']);
    check('the right password signs in, and the old phone out', $code === 200 && $token->token->fresh()->revoked, [$code, $body]);
    [$code, $body] = api('POST', '/api/customer/auth/check', ['phone_or_email' => $other->phone]);
    check('"does this number exist" gives no name or email', $code === 200 && !array_diff(array_keys($body['user'] ?? []), ['id', 'phone', 'user_type', 'is_active']), $body);

    // Many tries.
    $codes = [];
    for ($i = 0; $i < 9; $i++) {
        $codes[] = api('POST', '/api/customer/auth/forget-password', ['phone_or_email' => $other->phone])[0];
    }
    check('codes for one number are limited (each costs an SMS)', in_array(429, $codes, true), $codes);
});
