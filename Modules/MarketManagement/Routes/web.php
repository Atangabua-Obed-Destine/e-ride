<?php

use Illuminate\Support\Facades\Route;
use Modules\MarketManagement\Http\Controllers\Web\Admin\MarketAdminController;
use Modules\MarketManagement\Http\Controllers\Web\MarketPageController;

/*
| Public pages people open from WhatsApp: a shop, an item. No login.
*/
Route::middleware('throttle:120,1,market-page')->group(function () {
    Route::get('s/{slug}', [MarketPageController::class, 'shop'])->where('slug', '[a-z0-9-]+')->name('market.shop');
    Route::get('i/{code}', [MarketPageController::class, 'item'])->where('code', '[a-z0-9]+')->name('market.item');
    Route::get('i/{code}/app', [MarketPageController::class, 'getApp'])->where('code', '[a-z0-9]+')->name('market.get-app');
    Route::get('s/{slug}/app', [MarketPageController::class, 'shopApp'])->where('slug', '[a-z0-9-]+')->name('market.shop-app');
    Route::get('.well-known/assetlinks.json', [MarketPageController::class, 'assetLinks']);
});

/*
| A shop's own website, on its own address ({slug}.eride.innovakickstarter.com). PartnerHost points
| those requests here (Modules\MarketManagement\Lib\MarketSite); MarketSiteOnly refuses every other host.
*/
Route::prefix(\Modules\MarketManagement\Lib\MarketSite::PREFIX)->name('market.site.')
    ->middleware([\Modules\MarketManagement\Http\Middleware\MarketSiteOnly::class, 'throttle:180,1,market-site'])->group(function () {
        $pages = \Modules\MarketManagement\Http\Controllers\Web\Site\SitePageController::class;
        $account = \Modules\MarketManagement\Http\Controllers\Web\Site\SiteAccountController::class;
        $orders = \Modules\MarketManagement\Http\Controllers\Web\Site\SiteOrderController::class;
        $chats = \Modules\MarketManagement\Http\Controllers\Web\Site\SiteChatController::class;
        Route::get('/', [$pages, 'home'])->name('home');
        Route::get('i/{code}', [$pages, 'item'])->where('code', '[a-z0-9]+')->name('item');
        Route::get('about', [$pages, 'about'])->name('about');
        Route::get('sitemap.xml', [$pages, 'sitemap'])->name('sitemap');
        Route::get('robots.txt', [$pages, 'robots'])->name('robots');
        Route::get('signin', [$account, 'showSignIn'])->name('signin');
        Route::post('signin', [$account, 'signIn'])->middleware('throttle:10,1,market-site-signin')->name('signin.post');
        Route::get('register', [$account, 'showRegister'])->name('register');
        Route::post('register', [$account, 'register'])->middleware('throttle:5,1,market-site-register')->name('register.post');
        Route::post('signout', [$account, 'signOut'])->name('signout');
        Route::get('cart', [$orders, 'cart'])->name('cart');
        Route::post('cart/add', [$orders, 'add'])->name('cart.add');
        Route::post('cart', [$orders, 'update'])->name('cart.update');
        Route::middleware(\Modules\MarketManagement\Http\Middleware\MarketSiteOnly::class . ':auth')->group(function () use ($orders, $chats) {
            Route::get('checkout', [$orders, 'checkout'])->name('checkout');
            Route::post('checkout', [$orders, 'place'])->middleware('throttle:10,1,market-site-order')->name('checkout.post');
            Route::get('orders', [$orders, 'orders'])->name('orders');
            Route::get('orders/{code}', [$orders, 'order'])->where('code', '[A-Za-z0-9-]+')->name('order');
            Route::get('orders/{code}/state', [$orders, 'state'])->where('code', '[A-Za-z0-9-]+')->name('order.state');
            Route::post('orders/{code}/agree', [$orders, 'agree'])->where('code', '[A-Za-z0-9-]+')->name('order.agree');
            Route::post('orders/{code}/received', [$orders, 'received'])->where('code', '[A-Za-z0-9-]+')->name('order.received');
            Route::post('orders/{code}/missing', [$orders, 'notArrived'])->where('code', '[A-Za-z0-9-]+')->name('order.missing');
            Route::post('orders/{code}/cancel', [$orders, 'cancel'])->where('code', '[A-Za-z0-9-]+')->name('order.cancel');
            Route::post('chat/{code}', [$chats, 'start'])->where('code', '[a-z0-9]+')->name('chat.start');
            Route::get('messages', [$chats, 'index'])->name('chats');
            Route::get('messages/{id}', [$chats, 'show'])->where('id', '[A-Za-z0-9-]+')->name('chat');
            Route::post('messages/{id}', [$chats, 'send'])->where('id', '[A-Za-z0-9-]+')->middleware('throttle:30,1,market-site-send')->name('chat.send');
            Route::get('messages/{id}/new', [$chats, 'poll'])->where('id', '[A-Za-z0-9-]+')->name('chat.poll');
        });
        Route::any('{any}', [$pages, 'fallback'])->where('any', '.*')->name('fallback');
    });

/*
| Admin panel, sidebar "E-Ride Market".
*/
Route::group(['prefix' => 'admin/market', 'as' => 'admin.market.', 'middleware' => 'admin'], function () {
    Route::middleware('can:place_view')->group(function () {
        Route::get('/', [MarketAdminController::class, 'moderation'])->name('moderation');
        Route::get('shops', [MarketAdminController::class, 'shops'])->name('shops');
        Route::get('settings', [MarketAdminController::class, 'settings'])->name('settings');
        Route::get('orders', [MarketAdminController::class, 'orders'])->name('orders');
        Route::get('auctions', [MarketAdminController::class, 'auctions'])->name('auctions');
        Route::get('services', [MarketAdminController::class, 'services'])->name('services');
        Route::get('venues', [\Modules\MarketManagement\Http\Controllers\Web\Admin\MarketVenueAdminController::class, 'index'])->name('venues');
    });
    Route::middleware('can:place_edit')->group(function () {
        Route::post('items/{item}/decide', [MarketAdminController::class, 'decide'])->name('decide');
        Route::post('shops/{shop}/decide', [MarketAdminController::class, 'decideShop'])->name('decide-shop');
        Route::post('shops/{shop}/verify', [MarketAdminController::class, 'verify'])->name('verify');
        Route::post('shops/{shop}/reopen', [MarketAdminController::class, 'reopen'])->name('reopen');
        Route::post('settings', [MarketAdminController::class, 'saveSettings'])->name('settings.save');
        Route::post('order-rules', [MarketAdminController::class, 'saveOrderRules'])->name('order-rules');
        Route::post('auction-rules', [MarketAdminController::class, 'saveAuctionRules'])->name('auction-rules');
        Route::post('service-rules', [MarketAdminController::class, 'saveServiceRules'])->name('service-rules');
        Route::post('reviews/{review}/hide', [MarketAdminController::class, 'hideReview'])->name('review-hide');
        Route::get('venues/create', [\Modules\MarketManagement\Http\Controllers\Web\Admin\MarketVenueAdminController::class, 'form'])->name('venue-create');
        Route::get('venues/{venue}/edit', [\Modules\MarketManagement\Http\Controllers\Web\Admin\MarketVenueAdminController::class, 'form'])->name('venue-edit');
        Route::post('venues', [\Modules\MarketManagement\Http\Controllers\Web\Admin\MarketVenueAdminController::class, 'save'])->name('venue-store');
        Route::post('venues/{venue}', [\Modules\MarketManagement\Http\Controllers\Web\Admin\MarketVenueAdminController::class, 'save'])->name('venue-update');
    });
});

/*
| E-Ride Jobs: the job page people open from WhatsApp, "get the app", and the CV behind a signed link.
*/
Route::middleware('throttle:120,1,jobs-page')->group(function () {
    Route::get('j/{code}', [\Modules\MarketManagement\Http\Controllers\Web\JobPageController::class, 'job'])->where('code', '[a-z0-9]+')->name('jobs.page');
    Route::get('j/{code}/app', [\Modules\MarketManagement\Http\Controllers\Web\JobPageController::class, 'getApp'])->where('code', '[a-z0-9]+')->name('jobs.get-app');
    Route::get('jobs/cv/{card}', [\Modules\MarketManagement\Http\Controllers\Web\JobPageController::class, 'cv'])->middleware('signed')->name('jobs.cv');
    Route::get('jobs/voice/{card}', [\Modules\MarketManagement\Http\Controllers\Web\JobPageController::class, 'voice'])->middleware('signed')->name('jobs.voice');
});

/*
| Admin panel, sidebar "E-Ride Jobs".
*/
Route::group(['prefix' => 'admin/jobs', 'as' => 'admin.jobs.', 'middleware' => 'admin'], function () {
    Route::middleware('can:place_view')->group(function () {
        Route::get('/', [\Modules\MarketManagement\Http\Controllers\Web\Admin\JobAdminController::class, 'index'])->name('index');
        Route::get('employers', [\Modules\MarketManagement\Http\Controllers\Web\Admin\JobAdminController::class, 'employers'])->name('employers');
        Route::get('employers/{employer}/document', [\Modules\MarketManagement\Http\Controllers\Web\Admin\JobAdminController::class, 'document'])->name('document');
    });
    Route::middleware('can:place_edit')->group(function () {
        Route::post('{job}/decide', [\Modules\MarketManagement\Http\Controllers\Web\Admin\JobAdminController::class, 'decide'])->name('decide');
        Route::post('employers/{employer}/decide', [\Modules\MarketManagement\Http\Controllers\Web\Admin\JobAdminController::class, 'decideEmployer'])->name('decide-employer');
        Route::post('settings', [\Modules\MarketManagement\Http\Controllers\Web\Admin\JobAdminController::class, 'saveSettings'])->name('settings');
    });
});
