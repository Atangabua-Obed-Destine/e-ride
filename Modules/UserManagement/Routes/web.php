<?php

use Illuminate\Support\Facades\Route;
use Modules\UserManagement\Http\Controllers\Web\Admin\TestAccountController;
use Modules\UserManagement\Http\Controllers\NewsletterController;
use Modules\UserManagement\Http\Controllers\Web\Admin\CashCollectController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Customer\CustomerController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Customer\CustomerLevelController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Customer\CustomerWalletController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Driver\DriverController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Driver\DriverLevelController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Driver\IdentityVerificationController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Driver\WithdrawalController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Driver\WithdrawRequestController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Employee\EmployeeController;
use Modules\UserManagement\Http\Controllers\Web\Admin\Employee\EmployeeRoleController;
use Modules\UserManagement\Http\Controllers\Web\Admin\LevelAccessController;
use Modules\UserManagement\Http\Controllers\Web\Admin\WalletBonusController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::group(['prefix' => 'admin', 'as' => 'admin.', 'middleware' => 'admin'], function () {
    // Training and closed-test accounts: kept out of earning reports and the revenue share.
    Route::post('test-account/{id}', [TestAccountController::class, 'update'])->name('test-account.update')->whereUuid('id');
    Route::group(['prefix' => 'customer', 'as' => 'customer.'], function () {
        Route::controller(CustomerController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('store', 'store')->name('store');
            Route::get('edit/{id}', 'edit')->name('edit');
            Route::get('show/{id}', 'show')->name('show');
            Route::delete('delete/{id}', 'destroy')->name('delete');
            Route::put('update/{id}', 'update')->name('update');
            Route::get('update-status', 'updateStatus')->name('update-status');
            Route::get('get-all-ajax', 'getAllAjax')->name('get-all-ajax');
            Route::get('statistics', 'statistics')->name('statistics');
            Route::get('log', 'log')->name('log');
            Route::get('export', 'export')->name('export');
            Route::get('transaction-export/{id}', 'customerTransactionExport')->name('transaction-export');
            Route::get('trash', 'trash')->name('trash');
            Route::get('restore/{id}', 'restore')->name('restore');
            Route::get('get-level-wise-customer', 'getLevelWiseCustomer')->name('get-level-wise-customer');
            Route::delete('permanent-delete/{id}', 'permanentDelete')->name('permanent-delete');
        });
        Route::group(['prefix' => 'level', 'as' => 'level.'], function () {
            Route::controller(CustomerLevelController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('create', 'create')->name('create');
                Route::post('store', 'store')->name('store');
                Route::get('edit/{id}', 'edit')->name('edit');
                Route::delete('delete/{id}', 'destroy')->name('delete');
                Route::put('update/{id}', 'update')->name('update');
                Route::get('update-status', 'updateStatus')->name('update-status');
                Route::get('export', 'export')->name('export');
                Route::get('log', 'log')->name('log');
                Route::get('trash', 'trash')->name('trash');
                Route::get('restore/{id}', 'restore')->name('restore');
                Route::delete('permanent-delete/{id}', 'permanentDelete')->name('permanent-delete');
                Route::get('statistics', 'statistics')->name('statistics');
            });
            Route::group(['prefix' => 'access', 'as' => 'access.'], function () {
                Route::controller(LevelAccessController::class)->group(function () {
                    Route::get('store', 'store')->name('store');
                });
            });
        });
        Route::group(['prefix' => 'wallet', 'as' => 'wallet.'], function () {
            Route::controller(CustomerWalletController::class)->group(function () {
                Route::any('index', 'index')->name('index');
                Route::post('store', 'store')->name('store');
                Route::get('export', 'export')->name('export');
            });
        });
    });

    Route::group(['prefix' => 'driver', 'as' => 'driver.'], function () {
        Route::controller(DriverController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('store', 'store')->name('store');
            Route::get('edit/{id}', 'edit')->name('edit');
            Route::get('profile-update-request-list', 'profileUpdateRequestList')->name('profile-update-request-list');
            Route::get('profile-update-request-list-export', 'profileUpdateRequestListExport')->name('profile-update-request-list-export');
            Route::post('profile-update-request-approved-rejected/{id}', 'profileUpdateRequestApprovedOrRejected')->name('profile-update-request-approved-rejected');
            Route::get('show/{id}', 'show')->name('show');
            Route::delete('delete/{id}', 'destroy')->name('delete');
            Route::delete('permanent-delete/{id}', 'permanentDelete')->name('permanent-delete');
            Route::put('update/{id}', 'update')->name('update');
            Route::get('update-status', 'updateStatus')->name('update-status');
            Route::get('get-all-ajax', 'getAllAjax')->name('get-all-ajax');
            Route::get('get-all-ajax-vehicle', 'getAllAjaxVehicle')->name('get-all-ajax-vehicle');
            Route::get('statistics', 'statistics')->name('statistics');
            Route::get('log', 'log')->name('log');
            Route::get('trash', 'trash')->name('trash');
            Route::get('restore/{id}', 'restore')->name('restore');
            Route::get('export', 'export')->name('export');
            Route::get('transaction-export', 'driverTransactionExport')->name('transaction-export');
            Route::get('update-suspension-status/{id}', 'updateSuspensionStatus')->name('update-suspension-status');
            Route::get('mark-as-verified/{id}', 'markAsVerified')->name('mark-as-verified');
            Route::post('availability-schedule/{id}', 'storeAvailabilitySchedule')->name('availability-schedule.store');
            Route::delete('availability-schedule/{id}/slot/{scheduleId}', 'destroyAvailabilitySchedule')->name('availability-schedule.destroy');
            Route::post('same-time-for-every-day/{id}', 'updateSameTimeForEveryDay')->name('same-time-for-every-day.update');
        });


        Route::group(['prefix' => 'cash', 'as' => 'cash.'], function () {
            Route::get('/{id}', [CashCollectController::class, 'show'])->name('index');
            Route::post('collect/{id}', [CashCollectController::class, 'collect'])->name('collect');
        });

        Route::group(['prefix' => 'level', 'as' => 'level.'], function () {
            Route::controller(DriverLevelController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('create', 'create')->name('create');
                Route::post('store', 'store')->name('store');
                Route::get('edit/{id}', 'edit')->name('edit');
                Route::delete('delete/{id}', 'destroy')->name('delete');
                Route::put('update/{id}', 'update')->name('update');
                Route::get('update-status', 'updateStatus')->name('update-status');
                Route::get('statistics', 'statistics')->name('statistics');
                Route::get('log', 'log')->name('log');
                Route::get('export', 'export')->name('export');
                Route::get('trash', 'trash')->name('trash');
                Route::get('restore/{id}', 'restore')->name('restore');
                Route::delete('permanent-delete/{id}', 'permanentDelete')->name('permanent-delete');
            });

            Route::group(['prefix' => 'access', 'as' => 'access.'], function () {
                Route::controller(LevelAccessController::class)->group(function () {
                    Route::get('store', 'store')->name('store');
                });
            });
        });

        Route::controller(WithdrawalController::class)->group(function () {
            Route::group(['prefix' => 'withdraw-method', 'as' => 'withdraw-method.'], function () {
                Route::get('/', 'index')->name('index');
                Route::get('create', 'create')->name('create');
                Route::post('store', 'store')->name('store');
                Route::post('update/{id}', 'update')->name('update');
                Route::delete('delete/{id}', 'destroy')->name('delete');
                Route::get('edit/{id}', 'edit')->name('edit');
                Route::get('default-status-update', 'statusUpdate')->name('default-status-update');
                Route::get('active-status-update', 'activeUpdate')->name('active-status-update');
            });
        });
        Route::controller(WithdrawRequestController::class)->group(function () {
            Route::group(['prefix' => 'withdraw', 'as' => 'withdraw.'], function () {
                Route::get('requests', 'index')->name('requests');
                Route::get('request-details/{id}', 'requestDetails')->name('request-details');
                Route::post('action/{id}', 'action')->name('action');
                Route::post('multiple-action', 'multipleAction')->name('multiple-action');
                Route::get('single-invoice/{id}', 'singleInvoice')->name('single-invoice');
                Route::get('multiple-invoice', 'multipleInvoice')->name('multiple-invoice');
            });
        });

        Route::group(['prefix' => 'verification', 'as' => 'verification.'], function () {
            Route::controller(IdentityVerificationController::class)->group(function () {
                Route::get('unverified-list', 'unverifiedList')->name('unverified-list');
                Route::get('export-unverified-list', 'exportUnverifiedList')->name('export-unverified-list');
                Route::get('view-verification-request/{id}', 'viewVerificationRequest')->name('view-verification-request');
                Route::post('mark-as-verified/{id}', 'markAsVerified')->name('mark-as-verified');
                Route::get('mark-as-suspended/{id}', 'markAsSuspended')->name('mark-as-suspended');
            });
        });

    });

    Route::group(['prefix' => 'employee', 'as' => 'employee.'], function () {
        Route::controller(EmployeeController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('create', 'create')->name('create');
            Route::post('store', 'store')->name('store');
            Route::get('edit/{id}', 'edit')->name('edit');
            Route::get('show/{id}', 'show')->name('show');
            Route::delete('delete/{id}', 'destroy')->name('delete');
            Route::put('update/{id}', 'update')->name('update');
            Route::get('update-status', 'updateStatus')->name('update-status');
            Route::get('export', 'export')->name('export');
            Route::get('log', 'log')->name('log');
            Route::get('trash', 'trash')->name('trash');
            Route::get('restore/{id}', 'restore')->name('restore');
            Route::delete('permanent-delete/{id}', 'permanentDelete')->name('permanent-delete');
        });


        Route::group(['prefix' => 'role', 'as' => 'role.'], function () {
            Route::controller(EmployeeRoleController::class)->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('store', 'store')->name('store');
                Route::get('update-status/{id}', 'updateStatus')->name('update-status');
                Route::delete('delete/{id}', 'destroy')->name('delete');
                Route::get('edit/{id}', 'edit')->name('edit');
                Route::put('update/{id}', 'update')->name('update');
                Route::get('get-roles', 'getRoles')->name('get-roles');
                Route::get('log', 'log')->name('log');
                Route::get('export', 'export')->name('export');
            });
        });
    });

    Route::group(['prefix' => 'wallet-bonus', 'as' => 'wallet-bonus.'], function () {
        Route::controller(WalletBonusController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('store', 'store')->name('store');
            Route::get('edit/{id}', 'edit')->name('edit');
            Route::put('update/{id}', 'update')->name('update');
            Route::get('status', 'status')->name('status');
            Route::delete('delete/{id}', 'destroy')->name('delete');
            Route::get('export', 'export')->name('export');
        });
    });

    Route::group(['prefix' => 'newsletter', 'as' => 'newsletter.'], function () {
        Route::controller(NewsletterController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('export', 'export')->name('export');
        });
    });
});


// E-Ride ID Verified (admin): the review queue and how IDs are checked.
Route::group(['prefix' => 'admin/id-verification', 'as' => 'admin.id-verification.', 'middleware' => 'admin'], function () {
    $c = \Modules\UserManagement\Http\Controllers\Web\Admin\IdVerificationAdminController::class;
    Route::get('/', [$c, 'index'])->name('index');
    Route::post('settings', [$c, 'settings'])->name('settings');
    Route::get('{record}/file/{side}', [$c, 'file'])->name('file')->whereUuid('record')->where('side', 'front|back|selfie');
    Route::post('{record}/approve', [$c, 'approve'])->name('approve')->whereUuid('record');
    Route::post('{record}/refuse', [$c, 'refuse'])->name('refuse')->whereUuid('record');
});

// Accounts that were closed, and what closing one does: erase after some days, or hide.
Route::group(['prefix' => 'admin/closed-accounts', 'as' => 'admin.closed-accounts.', 'middleware' => 'admin'], function () {
    $c = \Modules\UserManagement\Http\Controllers\Web\Admin\ClosedAccountController::class;
    Route::get('/', [$c, 'index'])->name('index');
    Route::get('settings', [$c, 'settings'])->name('settings');
    Route::put('settings', [$c, 'saveSettings'])->name('settings.update');
    Route::put('{id}/keep', [$c, 'keep'])->name('keep')->whereUuid('id');
    Route::delete('{id}', [$c, 'erase'])->name('erase')->whereUuid('id');
});
