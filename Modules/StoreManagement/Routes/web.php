<?php

use Illuminate\Support\Facades\Route;
use App\Http\Middleware\VerifyCsrfToken;
use Modules\StoreManagement\Http\Controllers\Web\StorePayController;
use Modules\StoreManagement\Http\Controllers\Web\Admin\StoreController;
use Modules\StoreManagement\Http\Controllers\Web\Admin\StoreMoneyController;
use Modules\StoreManagement\Http\Controllers\Web\Admin\StoreOrderController;
use Modules\StoreManagement\Http\Controllers\Web\Admin\StoreRefundAdminController;
use Modules\StoreManagement\Http\Controllers\Web\Admin\StoreSettingController;
use Modules\StoreManagement\Http\Controllers\Web\Partner\AuthController;
use Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerOrderController;
use Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerRiderController;
use Modules\StoreManagement\Http\Controllers\Web\Partner\PortalController;
use Modules\StoreManagement\Http\Middleware\PartnerMiddleware;

/*
| Food & Shops. Admin screens live under admin/stores (sidebar "Food & Shops");
| the partner portal is a separate, phone-first site under /partner.
*/

Route::group(['prefix' => 'admin', 'as' => 'admin.', 'middleware' => 'admin'], function () {
    Route::group(['prefix' => 'stores', 'as' => 'store.'], function () {
        Route::middleware('can:store_view')->group(function () {
            Route::get('/', [StoreController::class, 'index'])->name('index');
            Route::get('{store}/payouts', [StoreController::class, 'payouts'])->name('payouts');
        });
        Route::middleware('can:store_add')->group(function () {
            Route::get('create', [StoreController::class, 'create'])->name('create');
            Route::post('/', [StoreController::class, 'store'])->name('store');
        });
        Route::middleware('can:store_edit')->group(function () {
            Route::get('{store}/edit', [StoreController::class, 'edit'])->name('edit');
            Route::put('{store}', [StoreController::class, 'update'])->name('update');
            Route::post('{store}/status', [StoreController::class, 'status'])->name('status');
            Route::get('{store}/menu', [StoreController::class, 'menu'])->name('menu');
            Route::post('{store}/menu/category/{category?}', [StoreController::class, 'saveCategory'])->name('menu.category.save');
            Route::delete('{store}/menu/category/{category}', [StoreController::class, 'deleteCategory'])->name('menu.category.delete');
            Route::post('{store}/menu/item/{item?}', [StoreController::class, 'saveItem'])->name('menu.item.save');
            Route::delete('{store}/menu/item/{item}', [StoreController::class, 'deleteItem'])->name('menu.item.delete');
            Route::post('{store}/menu/item/{item}/availability', [StoreController::class, 'itemAvailability'])->name('menu.item.availability');
            Route::post('{store}/payouts', [StoreController::class, 'recordPayout'])->name('payouts.record');
            // A business paid into its own Fapshi: the demo sandbox, switching it off, and statements paid by transfer.
            Route::post('{store}/own-payments/sandbox', [StoreController::class, 'ownPaymentsSandbox'])->name('own-payments.sandbox');
            Route::post('{store}/own-payments/off', [StoreController::class, 'ownPaymentsOff'])->name('own-payments.off');
            // What the general settings do not say for this business, and money between it and E-Ride outside its orders.
            Route::post('{store}/money-terms', [StoreMoneyController::class, 'terms'])->name('money-terms');
            Route::post('{store}/adjustments', [StoreMoneyController::class, 'adjust'])->name('adjustments.add');
            Route::post('{store}/adjustments/{adjustment}/to-balance', [StoreMoneyController::class, 'toBalance'])->name('adjustments.to-balance')->whereUuid('adjustment');
            Route::post('{store}/statements/{statement}/paid', [StoreController::class, 'statementPaid'])->name('statements.paid')->whereUuid('statement');
        });
        Route::delete('{store}', [StoreController::class, 'destroy'])->name('destroy')->middleware('can:store_delete');
    });

    Route::group(['prefix' => 'store-orders', 'as' => 'store-order.', 'middleware' => 'can:store_view'], function () {
        Route::get('/', [StoreOrderController::class, 'index'])->name('index');
        Route::get('{order}', [StoreOrderController::class, 'show'])->name('show');
        Route::post('{order}/cancel', [StoreOrderController::class, 'cancel'])->name('cancel')->middleware('can:store_edit');
        Route::post('{order}/refund', [StoreRefundAdminController::class, 'open'])->name('refund')->middleware('can:store_edit');
        Route::post('{order}/review-visibility', [StoreOrderController::class, 'reviewVisibility'])->name('review-visibility')->middleware('can:store_edit');
    });

    // Money back to customers: E-Ride decides, sends its own, follows the partners'.
    Route::group(['prefix' => 'store-refunds', 'as' => 'store-refund.', 'middleware' => 'can:store_view'], function () {
        Route::get('/', [StoreRefundAdminController::class, 'index'])->name('index');
        Route::middleware('can:store_edit')->whereUuid('refund')->group(function () {
            Route::put('{refund}/decide', [StoreRefundAdminController::class, 'decide'])->name('decide');
            Route::post('{refund}/sent', [StoreRefundAdminController::class, 'sent'])->name('sent');
            Route::post('{refund}/take-over', [StoreRefundAdminController::class, 'takeOver'])->name('take-over');
            Route::post('{refund}/dispute', [StoreRefundAdminController::class, 'dispute'])->name('dispute');
        });
    });

    // Whose money is whose: per partner, per order, and every payment checked with Fapshi.
    Route::group(['prefix' => 'store-money', 'as' => 'store-money.', 'middleware' => 'can:store_view'], function () {
        Route::get('/', [StoreMoneyController::class, 'index'])->name('index');
        Route::get('export', [StoreMoneyController::class, 'export'])->name('export')->middleware('can:store_edit');
        Route::post('payments/{payment}/check', [StoreMoneyController::class, 'check'])->name('check')->middleware(['can:store_edit', 'throttle:30,1,store-money-check'])->whereUuid('payment');
    });

    Route::group(['prefix' => 'store-resellers', 'as' => 'store-reseller.', 'middleware' => 'can:store_edit'], function () {
        Route::get('/', [\Modules\StoreManagement\Http\Controllers\Web\Admin\StoreResellerAdminController::class, 'index'])->name('index');
        Route::post('{id}/pay', [\Modules\StoreManagement\Http\Controllers\Web\Admin\StoreResellerAdminController::class, 'pay'])->name('pay');
        Route::post('{id}/status', [\Modules\StoreManagement\Http\Controllers\Web\Admin\StoreResellerAdminController::class, 'status'])->name('status');
    });

    Route::group(['prefix' => 'store-settings', 'as' => 'store-setting.', 'middleware' => 'can:store_edit'], function () {
        Route::get('/', [StoreSettingController::class, 'edit'])->name('edit');
        Route::put('/', [StoreSettingController::class, 'update'])->name('update');
    });
});

Route::group(['prefix' => 'partner', 'as' => 'partner.'], function () {
    Route::get('login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('login', [AuthController::class, 'login'])->name('login.submit')->middleware('throttle:10,1,store-login');
    Route::post('logout', [AuthController::class, 'logout'])->name('logout');

    Route::middleware(PartnerMiddleware::class)->group(function () {
        Route::get('/', [PartnerOrderController::class, 'board'])->name('orders');
        Route::get('orders/feed', [PartnerOrderController::class, 'feed'])->name('orders.feed');
        // The activity button on every page of the portal.
        Route::get('activity', [\App\Http\Controllers\StaffActivityController::class, 'store'])->name('activity');
        Route::post('activity', [\App\Http\Controllers\StaffActivityController::class, 'storeClaim'])->name('activity.claim');
        Route::match(['get', 'post'], 'activity/ask', [\App\Http\Controllers\StaffActivityController::class, 'ask'])->name('activity.ask')->defaults('panel', 'store')->middleware('throttle:40,1,store-ask');
        Route::get('orders/history', [PartnerOrderController::class, 'history'])->name('orders.history');
        Route::post('orders/{order}/accept', [PartnerOrderController::class, 'accept'])->name('orders.accept');
        Route::post('orders/{order}/reject', [PartnerOrderController::class, 'reject'])->name('orders.reject');
        Route::post('orders/{order}/ready', [PartnerOrderController::class, 'ready'])->name('orders.ready');
        Route::post('orders/{order}/hand-over', [PartnerOrderController::class, 'handOver'])->name('orders.hand-over');
        Route::post('orders/{order}/out', [PartnerOrderController::class, 'out'])->name('orders.out');
        Route::post('orders/{order}/use-rider', [PartnerOrderController::class, 'useRider'])->name('orders.use-rider');
        Route::post('orders/{order}/open-riders', [PartnerOrderController::class, 'openRiders'])->name('orders.open-riders');
        Route::get('orders/{order}/swaps', [PartnerOrderController::class, 'swaps'])->name('orders.swaps');
        Route::post('orders/{order}/propose', [PartnerOrderController::class, 'propose'])->name('orders.propose');

        Route::get('menu', [PortalController::class, 'menu'])->name('menu');
        Route::post('menu/category/{category?}', [PortalController::class, 'saveCategory'])->name('menu.category.save');
        Route::delete('menu/category/{category}', [PortalController::class, 'deleteCategory'])->name('menu.category.delete');
        Route::post('menu/item/{item?}', [PortalController::class, 'saveItem'])->name('menu.item.save');
        Route::delete('menu/item/{item}', [PortalController::class, 'deleteItem'])->name('menu.item.delete');
        Route::post('menu/item/{item}/availability', [PortalController::class, 'itemAvailability'])->name('menu.item.availability');

        Route::get('store', [PortalController::class, 'profile'])->name('store');
        Route::put('store', [PortalController::class, 'updateProfile'])->name('store.update');
        Route::post('store/open', [PortalController::class, 'toggleOpen'])->name('store.open');
        Route::get('riders', [PartnerRiderController::class, 'index'])->name('riders');
        Route::post('riders', [PartnerRiderController::class, 'add'])->name('riders.add');
        Route::post('riders/mode', [PartnerRiderController::class, 'mode'])->name('riders.mode');
        Route::delete('riders/{driver}', [PartnerRiderController::class, 'remove'])->name('riders.remove');
        Route::get('earnings', [PortalController::class, 'earnings'])->name('earnings');
        Route::get('share', [PortalController::class, 'share'])->name('share');
        // Customers who ask for their money back.
        Route::get('refunds', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerRefundController::class, 'index'])->name('refunds');
        Route::post('refunds/{refund}/answer', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerRefundController::class, 'answer'])->name('refunds.answer')->whereUuid('refund');
        Route::post('refunds/{refund}/sent', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerRefundController::class, 'sent'])->name('refunds.sent')->whereUuid('refund');
        // Mobile Money: the business's own Fapshi, weekly statements, money to send back (owner only).
        Route::get('payments', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPaymentsController::class, 'index'])->name('payments');
        Route::post('payments/keys', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPaymentsController::class, 'saveKeys'])->name('payments.keys')->middleware('throttle:20,1,store-fapshi');
        Route::post('payments/test', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPaymentsController::class, 'test'])->name('payments.test')->middleware('throttle:20,1,store-fapshi');
        Route::post('payments/toggle', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPaymentsController::class, 'toggle'])->name('payments.toggle');
        Route::post('payments/statements/{statement}/pay', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPaymentsController::class, 'payStatement'])->name('payments.statement.pay')->whereUuid('statement')->middleware('throttle:10,1,store-statement-pay');
        Route::post('payments/pay-now', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPaymentsController::class, 'payNow'])->name('payments.pay-now')->middleware('throttle:10,1,store-statement-pay');
        Route::post('share/look', [PortalController::class, 'saveLook'])->name('share.look');
        Route::post('share/design', [PortalController::class, 'saveDesign'])->name('share.design')->middleware('throttle:10,1,store-share-design');
        Route::post('share/design/remove', [PortalController::class, 'removeDesign'])->name('share.design.remove');
        // POS Innova: a key per branch and linking its products to the menu (owner only: not in StoreTeam::ROUTES).
        Route::get('pos', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPosController::class, 'index'])->name('pos');
        Route::post('pos/link', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPosController::class, 'createLink'])->name('pos.link')->middleware('throttle:10,1,store-pos-link');
        Route::post('pos/{link}/revoke', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPosController::class, 'revoke'])->name('pos.revoke')->whereUuid('link');
        Route::post('pos/{link}/link-suggested', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPosController::class, 'linkSuggested'])->name('pos.link-suggested')->whereUuid('link');
        Route::post('pos/item/{item}/link', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPosController::class, 'linkItem'])->name('pos.item.link')->whereUuid('item');
        Route::post('pos/item/{item}/create', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerPosController::class, 'createItem'])->name('pos.item.create')->whereUuid('item');
        // The team (the owner's only: staff logins are refused by PartnerMiddleware).
        Route::get('team', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerTeamController::class, 'index'])->name('team');
        Route::post('team', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerTeamController::class, 'add'])->name('team.add');
        Route::post('team/{staff}', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerTeamController::class, 'update'])->name('team.update');
        Route::post('team/{staff}/password', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerTeamController::class, 'password'])->name('team.password');
        Route::post('team/{staff}/remove', [\Modules\StoreManagement\Http\Controllers\Web\Partner\PartnerTeamController::class, 'remove'])->name('team.remove');
    });
});

/*
| A partner's public store page, shared on WhatsApp: [domain]/f/<slug>, and "get the app" for it.
*/
Route::middleware('throttle:120,1,store-page')->group(function () {
    Route::get('f/{slug}', [\Modules\StoreManagement\Http\Controllers\Web\StorePageController::class, 'page'])->where('slug', '[a-z0-9-]+')->name('store.page');
    Route::get('f/{slug}/app', [\Modules\StoreManagement\Http\Controllers\Web\StorePageController::class, 'getApp'])->where('slug', '[a-z0-9-]+')->name('store.get-app');
});

/*
| Mobile money into a business's own Fapshi account (StorePayController). None of these URLs contain
| "success" or "fail": the app's payment screen closes on the first one that does.
*/
Route::group(['prefix' => 'store', 'as' => 'store.'], function () {
    Route::post('fapshi/{code}', [StorePayController::class, 'webhook'])->name('fapshi.webhook')->where('code', '[a-z0-9]{8,24}')
        ->withoutMiddleware([VerifyCsrfToken::class])->middleware('throttle:120,1,store-webhook');
    Route::get('pay/{reference}/return', [StorePayController::class, 'return'])->name('pay.return')->where('reference', 'store-[A-Za-z0-9-]{3,60}');
    Route::get('pay/{reference}/check', [StorePayController::class, 'check'])->name('pay.check')->where('reference', 'store-[A-Za-z0-9-]{3,60}')
        ->middleware('throttle:60,1,store-pay-check');
});
