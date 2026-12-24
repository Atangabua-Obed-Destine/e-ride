<?php

use App\Http\Controllers\BlogController;
use App\Http\Controllers\LandingPageController;
use App\Http\Controllers\ParcelTrackingController;
use App\Http\Controllers\PaymentRecordController;
use App\Http\Controllers\RealTimeLocationSharingController;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Route;
use Modules\TripManagement\Entities\TripRequest;
use Pusher\Pusher;
use Pusher\PusherException;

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

// A partner's own app (on its address {slug}.{base}, App\Lib\PartnerAddresses): manifest and icon. Elsewhere 404.
Route::get('app.webmanifest', [\App\Http\Controllers\PartnerAppController::class, 'manifest'])->name('partner-app.manifest');
Route::get('app-icon/{size}.png', [\App\Http\Controllers\PartnerAppController::class, 'icon'])->where('size', '192|512')->name('partner-app.icon');

// A private paper (ID picture, licence...), only through the signed address made by App\Lib\PrivateFiles.
Route::get('papers/{path}', [\App\Http\Controllers\PapersController::class, 'show'])->where('path', '.+')->middleware('signed')->name('papers.show');

Route::controller(LandingPageController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('/get-app', 'getApp')->name('get-app');
    Route::get('/city', 'city')->name('landing.city')->middleware('throttle:20,1,landing-city');
    Route::get('/contact-us', 'contactUs')->name('contact-us');
    Route::get('/about-us', 'aboutUs')->name('about-us');

    Route::group(['prefix' => 'newsletter-subscription', 'as' => 'newsletter-subscription.'], function (){
        Route::post('/', 'storeNewsletterSubscription')->name('store');
    });
});
// Policies, and closing an account without the app (App\Lib\LegalWords: English and French).
Route::controller(\App\Http\Controllers\LegalPageController::class)->group(function () {
    Route::get('/terms', 'terms')->name('terms');
    Route::get('/privacy', 'privacy')->name('privacy');
    Route::get('/refund-policy', 'refund')->name('refund-policy');
    Route::get('/delete-account', 'showClose')->name('close-account');
    Route::post('/delete-account/check', 'check')->name('close-account.check')->middleware('throttle:sign-in');
    Route::post('/delete-account', 'close')->name('close-account.close')->middleware('throttle:10,1,close-account');
});
Route::controller(BlogController::class)->group(function () {
    Route::group(['prefix' => 'blog', 'as' => 'blog.'], function (){
        Route::get('/', 'index')->name('index');
        Route::get('customer-app-download', 'customerAppDownload')->name('customer-app-download');
        Route::get('driver-app-download', 'driverAppDownload')->name('driver-app-download');
        Route::get('search', 'search')->name('search');
        Route::get('search-suggestions', 'searchSuggestions')->name('search-suggestions');
        Route::get('popular-blogs', 'popularBlogs')->name('popular-blogs');
        Route::get('author/{author}', 'author')->name('author');
        Route::get('{category_slug}', 'category')->name('category');
        Route::get('details/{blog_slug}', 'details')->name('details');
    });
});
Route::get('track-parcel/{id}', [ParcelTrackingController::class, 'trackingParcel'])->name('track-parcel');

Route::get('add-payment-request', [PaymentRecordController::class, 'index']);

Route::get('payment-success', [PaymentRecordController::class, 'success'])->name('payment-success');
Route::get('payment-fail', [PaymentRecordController::class, 'fail'])->name('payment-fail');
Route::get('payment-cancel', [PaymentRecordController::class, 'cancel'])->name('payment-cancel');
Route::get('gateway-inactive', [PaymentRecordController::class, 'gatewayInactive'])->name('gateway-inactive');

// Share trip: the public page friends, family or a parcel's receiver open.
Route::get('t/{token}', [\App\Http\Controllers\TripShareController::class, 'page'])->name('trip-share')->middleware('throttle:60,1,share-page');
Route::get('locate-user/{userId}/{token}', [RealTimeLocationSharingController::class, 'index'])->name('locate-user');
Route::get('locate-driver/{userId}/{token}', [RealTimeLocationSharingController::class, 'index'])->name('locate-driver');
