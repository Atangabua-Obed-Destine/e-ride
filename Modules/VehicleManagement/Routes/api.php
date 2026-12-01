<?php

use Illuminate\Support\Facades\Route;
use Modules\VehicleManagement\Http\Controllers\Api\Customer\VehicleCategoryController as CustomerVehicleCategoryController;
use Modules\VehicleManagement\Http\Controllers\Api\Driver\VehicleBrandController;
use Modules\VehicleManagement\Http\Controllers\Api\Driver\VehicleCategoryController;
use Modules\VehicleManagement\Http\Controllers\Api\Driver\VehicleController;
use Modules\VehicleManagement\Http\Controllers\Api\Driver\VehicleModelController;


Route::group(['prefix' => 'customer'], function () {
    Route::group(['prefix' => 'vehicle', 'middleware' => ['auth:api', 'maintenance_mode']], function () {


        Route::group(['prefix' => 'category'], function () {
            Route::controller(CustomerVehicleCategoryController::class)->group(function () {
                Route::get('/', 'categoryFareList');
                Route::get('details/{id}', 'details');
            });
        });
    });
});


Route::group(['prefix' => 'driver'], function () {
    Route::group(['prefix' => 'vehicle', 'middleware' => ['auth:api', 'maintenance_mode']], function () {

        Route::controller(VehicleController::class)->group(function () {
            Route::post('/store', 'store');
            Route::post('/update/{id}', 'update');
        });
        // The car as customers see it: colour and photos, set by the driver.
        Route::get('/looks', [\Modules\VehicleManagement\Http\Controllers\Api\Driver\VehicleLooksController::class, 'show']);
        Route::post('/looks', [\Modules\VehicleManagement\Http\Controllers\Api\Driver\VehicleLooksController::class, 'update']);
        Route::group(['prefix' => 'category'], function () {
            Route::controller(VehicleCategoryController::class)->group(function () {
                Route::get('/list', 'list');
            });
        });

        Route::group(['prefix' => 'brand'], function () {
            Route::controller(VehicleBrandController::class)->group(function () {
                Route::get('/list', 'brandList');
            });
        });

        Route::group(['prefix' => 'model'], function () {
            Route::controller(VehicleModelController::class)->group(function () {
                Route::get('/list', 'modelList');
            });
        });
    });
});
