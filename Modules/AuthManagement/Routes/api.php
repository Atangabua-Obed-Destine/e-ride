<?php

use Illuminate\Support\Facades\Route;

Route::controller(\Modules\AuthManagement\Http\Controllers\Api\AuthController::class)->group(function () {
    Route::group(['prefix' => 'customer'], function () {
        Route::group(['prefix' => 'auth'], function () {
            Route::post('registration', 'register')->name('customer-registration')->middleware('throttle:sign-in');
            Route::post('registration-from-otp', 'registrationFromOtp')->middleware('throttle:sign-in');
            Route::post('login', 'login')->name('customer-login')->middleware('throttle:sign-in');
            Route::post('social-login', 'customerSocialLogin')->middleware('throttle:sign-in');
            Route::post('registration-from-social', 'registrationFromSocial')->middleware('throttle:sign-in');
            Route::post('update-data', 'updateData')->middleware('throttle:sign-in');
            //login
            Route::post('otp-login', 'otpLogin')->middleware('throttle:send-code');
            Route::post('check', 'userExistOrNotChecking')->middleware('throttle:sign-in');
            // reset or forget password
            Route::post('forget-password', 'forgetPassword')->middleware('throttle:send-code');
            Route::post('reset-password', 'resetPassword')->middleware('throttle:check-code');
            Route::post('otp-verification', 'otpVerification')->middleware('throttle:check-code');
            Route::post('firebase-otp-verification', 'firebaseOtpVerification')->middleware('throttle:check-code');
            //send otp for otp login or reset
            Route::post('send-otp', 'sendOtp')->middleware('throttle:send-code');

        });
        Route::group(['middleware' => ['auth:api', 'maintenance_mode']], function () {
            Route::group(['prefix' => 'update'], function () {
                Route::put('fcm-token',  'updateFcmToken');
            });
        });
    });

    //driver routes
    Route::group(['prefix' => 'driver'], function () {
        Route::group(['prefix' => 'auth'], function () {
            Route::post('registration', 'register')->name('driver-registration')->middleware('throttle:sign-in');
            Route::post('registration-from-otp', 'registrationFromOtp')->middleware('throttle:sign-in');
            Route::post('update-data', 'updateData')->middleware('throttle:sign-in');
            Route::post('login', 'login')->name('driver-login')->middleware('throttle:sign-in');
            Route::post('send-otp', 'sendOtp')->middleware('throttle:send-code');
            Route::post('check', 'userExistOrNotChecking')->middleware('throttle:sign-in');
            Route::post('forget-password', 'forgetPassword')->middleware('throttle:send-code');
            Route::post('reset-password', 'resetPassword')->middleware('throttle:check-code');
            Route::post('otp-verification', 'otpVerification')->middleware('throttle:check-code');
            Route::post('firebase-otp-verification', 'firebaseOtpVerification')->middleware('throttle:check-code');
        });

        Route::group(['middleware' => ['auth:api', 'maintenance_mode']], function () {
            Route::group(['prefix' => 'update'], function () {
                Route::put('fcm-token',  'updateFcmToken');
            });

            Route::post('verify-or-set-password-for-biometric', 'verifyOrSetPasswordForBiometric');
        });

    });

    Route::group(['prefix' => 'user', 'middleware' => ['auth:api', 'maintenance_mode']], function () {
        Route::post('logout', 'logout')->name('logout');
        Route::get('closing', 'closing');
        Route::post('delete', 'delete')->name('delete');
        Route::post('change-password', 'changePassword');
        Route::get('consents', [\Modules\UserManagement\Http\Controllers\Api\ConsentController::class, 'show']);
        Route::post('consents', [\Modules\UserManagement\Http\Controllers\Api\ConsentController::class, 'store'])->middleware('throttle:20,1,consents');
    });

});
