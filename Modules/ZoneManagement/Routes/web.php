<?php

use Illuminate\Support\Facades\Route;
use Modules\ZoneManagement\Http\Controllers\Web\Admin\CityAdminController;
use Modules\ZoneManagement\Http\Controllers\Web\Admin\SafetyAdminController;
use Modules\ZoneManagement\Http\Controllers\Web\Admin\ZoneController;

//New Route Mamun
Route::group(['prefix' => 'admin', 'as' => 'admin.', 'middleware' => 'admin'], function () {
    Route::group(['prefix' => 'zone', 'as' => 'zone.'], function () {
        Route::controller(ZoneController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('store', 'store')->name('store');
            Route::get('edit/{id}', 'edit')->name('edit');
            Route::put('update/{id}', 'update')->name('update');
            Route::delete('delete/{id}', 'destroy')->name('delete');
            Route::get('status', 'status')->name('status');
            Route::get('trashed', 'trashed')->name('trashed');
            Route::get('restore/{id}', 'restore')->name('restore');
            Route::delete('permanent-delete/{id}', 'permanentDelete')->name('permanent-delete');
            Route::get('get-zones', 'getZones')->name('get-zones');
            Route::get('get-coordinates/{id}', 'getCoordinates')->name('getCoordinates');
            Route::get('export', 'export')->name('export');
            Route::get('log', 'log')->name('log');
            Route::group(['prefix' => 'extra-fare', 'as' => 'extra-fare.'], function () {
                Route::post('store-all-zone', 'storeAllZoneExtraFare')->name('store-all-zone');
                Route::post('store', 'storeExtraFare')->name('store');
                Route::get('edit/{id}', 'editExtraFare')->name('edit');
                Route::get('status', 'statusExtraFare')->name('status');
            });
        });

    });
});

// Safety map: danger reports, pauses and no-go areas.
Route::group(['prefix' => 'admin/safety', 'as' => 'admin.safety.', 'middleware' => 'admin'], function () {
    Route::get('/', [SafetyAdminController::class, 'index'])->name('index')->middleware('can:zone_view');
    Route::middleware('can:zone_edit')->group(function () {
        Route::post('pause', [SafetyAdminController::class, 'pause'])->name('pause');
        Route::post('areas/{area}/confirm', [SafetyAdminController::class, 'confirm'])->name('confirm');
        Route::post('areas/{area}/lift', [SafetyAdminController::class, 'lift'])->name('lift');
        Route::post('reports/{report}', [SafetyAdminController::class, 'report'])->name('report');
        Route::post('settings', [SafetyAdminController::class, 'settings'])->name('settings');
        Route::post('checkin-settings', [SafetyAdminController::class, 'checkinSettings'])->name('checkin-settings');
        Route::post('support-desk', [SafetyAdminController::class, 'supportDesk'])->name('support-desk');
    });
});

// Cities: how each does, opening the next, its settings, drivers' papers. "setup" is for whoever may change areas.
Route::post('admin/city/pick', [CityAdminController::class, 'pick'])->name('admin.city.pick')->middleware('admin');
Route::group(['prefix' => 'admin/cities', 'as' => 'admin.cities.', 'middleware' => 'admin'], function () {
    Route::middleware('can:zone_view')->group(function () {
        Route::get('/', [CityAdminController::class, 'index'])->name('index');
        Route::get('papers', [CityAdminController::class, 'papers'])->name('papers');
        Route::get('papers/{permit}/{key}', [CityAdminController::class, 'paper'])->name('paper')->whereNumber('permit');
        Route::get('{city}', [CityAdminController::class, 'show'])->name('show')->whereNumber('city');
    });
    Route::middleware('can:zone_edit')->group(function () {
        Route::post('papers/{permit}', [CityAdminController::class, 'decide'])->name('papers.decide')->whereNumber('permit');
        Route::group(['prefix' => 'setup'], function () {
            Route::post('/', [CityAdminController::class, 'store'])->name('store');
            Route::post('look', [CityAdminController::class, 'look'])->name('look');
            Route::post('{city}/status', [CityAdminController::class, 'status'])->name('status');
            Route::post('{city}/area', [CityAdminController::class, 'area'])->name('area');
            Route::post('{city}/fares', [CityAdminController::class, 'fares'])->name('fares');
            Route::post('{city}/say/{step}', [CityAdminController::class, 'say'])->name('say');
            Route::post('{city}/rehearse', [CityAdminController::class, 'rehearse'])->name('rehearse');
            Route::post('{city}/settings', [CityAdminController::class, 'settings'])->name('settings');
            Route::get('{city}/map', [CityAdminController::class, 'map'])->name('map');
            Route::post('{city}/map', [CityAdminController::class, 'addPlaces'])->name('map.add');
        });
    });
});
