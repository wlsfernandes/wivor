<?php

use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\EventAnalyticsController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\EventFaceSearchController;
use App\Http\Controllers\Frontend\PhotographerRegistrationController;
use App\Http\Controllers\Frontend\PolicyController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PayPalController;
use App\Http\Controllers\PhotographerController;
use App\Http\Controllers\PhotographerPayoutController;
use App\Http\Controllers\PhotographerUploadController;
use App\Http\Controllers\PhotoDeliveryController;
use App\Http\Controllers\PhotoRemovalRequestController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\UserController;
use App\Models\WebsitePolicy;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Session;

/*
|--------------------------------------------------------------------------
| Frontend Routes
|--------------------------------------------------------------------------
|
| These routes serve public pages and authenticated non-admin workflows.
|
*/

Route::get('/', [HomeController::class, 'welcome'])->name('welcome');

Route::get('/lang/{lang}', function ($lang) {
    Session::put('locale', $lang);

    return redirect()->back();
})->name('lang.switch');

// Event pages
Route::get('/list-events', [EventController::class, 'listEvents'])->name('events.listEvents');

Route::middleware('auth')->group(function () {
    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::get('/events/analytics', [EventAnalyticsController::class, 'index'])->name('events.analytics');
    Route::get('/events/create', [EventController::class, 'create'])->name('events.create');
    Route::post('/events', [EventController::class, 'store'])->name('events.store');
    Route::patch('/events/{event}/publish', [EventController::class, 'publish'])->name('events.publish');
    Route::patch('/events/{event}/photos-live', [EventController::class, 'togglePhotosLive'])->name('events.photos-live');
    Route::get('/events/{event}/edit', [EventController::class, 'edit'])->name('events.edit');
    Route::put('/events/{event}', [EventController::class, 'update'])->name('events.update');
    Route::delete('/events/{event}', [EventController::class, 'destroy'])->name('events.destroy');
});

Route::get('/events/{event:slug}', [EventController::class, 'show'])->name('events.show');
Route::post('/events/{event:slug}/face-search', EventFaceSearchController::class)->name('events.face-search');
Route::get('/events/{event:slug}/photos', [EventController::class, 'gallery'])->name('events.photos.index');
Route::get('/events/{event:slug}/photos/{photo}', [PhotoDeliveryController::class, 'gallery'])->name('events.photos.show');
Route::get('/events/{event:slug}/photos/{photo}/image.jpg', [PhotoDeliveryController::class, 'image'])->name('events.photos.image');
Route::get('/events/{event:slug}/photos/{photo}/report', [PhotoRemovalRequestController::class, 'create'])->name('photos.removal-requests.create');
Route::post('/events/{event:slug}/photos/{photo}/report', [PhotoRemovalRequestController::class, 'store'])->name('photos.removal-requests.store');

// Cart (guest checkout selection)
Route::get('/cart', [CartController::class, 'index'])->name('cart.show');
Route::post('/cart/items', [CartController::class, 'store'])->name('cart.items.store');
Route::delete('/cart/items/{photo}', [CartController::class, 'destroy'])->name('cart.items.destroy');
Route::post('/cart/promo-code', [CartController::class, 'applyPromoCode'])->name('cart.promo-code.store');
Route::delete('/cart/promo-code', [CartController::class, 'removePromoCode'])->name('cart.promo-code.destroy');
Route::delete('/cart', [CartController::class, 'clear'])->name('cart.clear');

// Checkout (guest, Stripe-hosted)
Route::post('/checkout', [CheckoutController::class, 'store'])->block(10, 10)->name('checkout.store');
Route::get('/checkout/{order}/success', [CheckoutController::class, 'success'])->name('checkout.success');
Route::get('/checkout/{order}/cancel', [CheckoutController::class, 'cancel'])->name('checkout.cancel');

// Secure order and download page (guest, token-gated)
Route::get('/orders/{accessToken}', [OrderController::class, 'show'])->name('orders.show');
Route::get('/orders/{accessToken}/photos/{photo}/download', [OrderController::class, 'download'])->name('orders.download');

Route::get('/sitemap.xml', [SitemapController::class, 'index'])->name('sitemap.index');
Route::get('/sitemaps/events-{page}.xml', [SitemapController::class, 'events'])->whereNumber('page')->name('sitemap.events');

// Public policies and support
Route::get('/privacy', [PolicyController::class, 'show'])
    ->defaults('policy', WebsitePolicy::PRIVACY)
    ->name('privacy');
Route::get('/terms', [PolicyController::class, 'show'])
    ->defaults('policy', WebsitePolicy::TERMS)
    ->name('terms');
Route::get('/refund-policy', [PolicyController::class, 'show'])
    ->defaults('policy', WebsitePolicy::REFUND)
    ->name('refund-policy');
Route::get('/photographer-terms', [PolicyController::class, 'show'])
    ->defaults('policy', WebsitePolicy::PHOTOGRAPHER_TERMS)
    ->name('photographer-terms');
Route::get('/biometric-notice', [PolicyController::class, 'show'])
    ->defaults('policy', WebsitePolicy::BIOMETRIC_NOTICE)
    ->name('biometric-notice');
Route::get('/photo-removal', [PhotoRemovalRequestController::class, 'general'])->name('photo-removal.create');
Route::post('/photo-removal', [PhotoRemovalRequestController::class, 'storeGeneral'])->name('photo-removal.store');
Route::view('/contact', 'frontend.v1.pages.contact')->name('contact_us');

Route::get('/about', [HomeController::class, 'aboutUs'])->name('about');
Route::permanentRedirect('/about-us', '/about')->name('about_us');
Route::view('/faq', 'frontend.v1.pages.faq')->name('faq');
Route::view('/how-it-works', 'frontend.v1.pages.how-it-works')->name('how-it-works');
Route::view('/organizers', 'frontend.v1.pages.organizers')->name('organizers');
// Temporary until the athlete search page ships (marketing site plan 2).
Route::redirect('/athletes', '/list-events')->name('athletes');
Route::get('/our-team', [HomeController::class, 'ourTeam'])->name('our_team');
Route::get('/photobook', [HomeController::class, 'photobook'])->name('photobook');
Route::get('/wilson-fernandes-junior', [HomeController::class, 'junior'])->name('junior');
Route::get('/victor', [HomeController::class, 'victor'])->name('victor');
Route::get('/carlos', [HomeController::class, 'carlos'])->name('carlos');
Route::get('/photographers', [PhotographerController::class, 'photographers'])->name('photographers');
Route::get('/how-to-upload-photos', [PhotographerController::class, 'howToUploadPhotos'])->name('how-to-upload-photos');
Route::get('/testimonials', [HomeController::class, 'testimonials'])->name('testimonials');
Route::get('/photographers', [PhotographerController::class, 'photographers'])->name('photographers');
Route::get('/photobook', [PhotographerController::class, 'photobook'])->name('photobook');
Route::get('/signup', [HomeController::class, 'signUp'])->name('signUp');
Route::post('/registerPhotographer', [PhotographerRegistrationController::class, 'store'])
    ->middleware('throttle:photographer-registration')
    ->name('registerPhotographer');
Route::post('/registerUser', [UserController::class, 'registerUser'])->name('registerUser');
Route::post('/send-email', [ContactController::class, 'sendEmail'])
    ->middleware('throttle:contact-form')
    ->name('contact.send');

Route::middleware('auth')->group(function () {
    Route::middleware('can:photographer-account')->group(function () {
        Route::get('/photographers/application-status', [PhotographerController::class, 'applicationStatus'])->name('photographer.application-status');
    });

    // Approved and email-verified photographer routes
    Route::middleware(['verified', 'can:access-photographer'])->group(function () {
        Route::get('/photographers/dashboard', [PhotographerController::class, 'dashboard'])->name('photographer.dashboard');
        Route::get('/photographers/all-events', [PhotographerController::class, 'allEvents'])->name('photographer.allEvents');
        Route::get('/photographers/my-events', [PhotographerController::class, 'myEvents'])->name('photographer.myEvents');
        Route::get('/photographers/new-event', [PhotographerController::class, 'newEvent'])->name('photographer.newEvent');
        Route::post('/photographers/event/create', [EventController::class, 'store'])->name('eventCreatedByPhotographer');

        Route::post('/photographers/payouts/start', [PhotographerPayoutController::class, 'start'])->name('photographer.payouts.start');
        Route::get('/photographers/payouts/refresh', [PhotographerPayoutController::class, 'refresh'])->name('photographer.payouts.refresh');
        Route::get('/photographers/payouts/return', [PhotographerPayoutController::class, 'returned'])->name('photographer.payouts.return');
        Route::post('/photographers/payouts/status', [PhotographerPayoutController::class, 'synchronize'])->name('photographer.payouts.status');
        Route::post('/photographers/payouts/dashboard', [PhotographerPayoutController::class, 'dashboard'])->name('photographer.payouts.dashboard');

        Route::prefix('/photographers/events/{event}/uploads')->name('photographer.uploads.')->group(function () {
            Route::get('/', [PhotographerUploadController::class, 'show'])->name('show');
            Route::post('/batches', [PhotographerUploadController::class, 'createBatch'])->name('batches.store');
            Route::get('/status', [PhotographerUploadController::class, 'statuses'])->name('status');
            Route::post('/photos/{photo}/complete', [PhotographerUploadController::class, 'complete'])->name('complete');
            Route::post('/photos/{photo}/retry-url', [PhotographerUploadController::class, 'retryUrl'])->name('retry-url');
            Route::post('/photos/{photo}/upload-failed', [PhotographerUploadController::class, 'reportFailure'])
                ->middleware('throttle:photo-upload-failures')->name('upload-failed');
            Route::get('/photos/{photo}/preview', [PhotoDeliveryController::class, 'photographerPreview'])->name('preview');
            Route::delete('/photos/{photo}', [PhotographerUploadController::class, 'destroy'])->name('destroy');
            Route::post('/publish', [PhotographerUploadController::class, 'publish'])->name('publish');
        });
    });

    Route::middleware('can:access-customer')->group(function () {
        Route::get('/customer/dashboard', [CustomerController::class, 'dashboard'])->name('customer.dashboard');
    });

    // PayPal
    Route::get('paypal/payment/{id}', [PayPalController::class, 'createPayment'])->name('paypal.payment');
    Route::get('paypal/capture', [PayPalController::class, 'capturePayment'])->name('paypal.capture');
    Route::get('payment/success', function () {
        return view('paypal.payment-success');
    })->name('success');
    Route::get('payment/error', function () {
        return view('paypal.payment-failed');
    })->name('error');
    Route::get('test/paypal', function () {
        return view('paypal.test-paypal');
    })->name('test.paypal');
});

Route::middleware('auth')->group(function () {
    Route::get('index/{locale}', [HomeController::class, 'lang']);
    Route::post('/formsubmit', [HomeController::class, 'FormSubmit'])->name('FormSubmit');
    Route::get('{any}', [HomeController::class, 'index']);
});
