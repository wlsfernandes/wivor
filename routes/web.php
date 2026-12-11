<?php

use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\CrmSesNotificationController;
use App\Http\Controllers\CrmUnsubscribeController;
use App\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Shared Web Routes
|--------------------------------------------------------------------------
|
| Authentication routes are shared by the frontend and admin areas.
|
*/

Auth::routes(['register' => false, 'verify' => true]);

// Unsubscribe links in CRM emails. The signature protects them, so the one-click POST from mail clients skips CSRF.
// Throttled per link: mail providers send one-click POSTs for many recipients from the same IPs.
Route::middleware(['signed', 'throttle:crm-unsubscribe'])->group(function () {
    Route::get('/crm/unsubscribe/{recipient}', [CrmUnsubscribeController::class, 'show'])->name('crm.unsubscribe');
    Route::post('/crm/unsubscribe/{recipient}', [CrmUnsubscribeController::class, 'store'])
        ->withoutMiddleware(PreventRequestForgery::class)
        ->name('crm.unsubscribe.store');
});

// Amazon SNS posts SES bounce and complaint events here; the AWS signature replaces CSRF.
Route::post('/crm/ses/notifications', CrmSesNotificationController::class)
    ->withoutMiddleware(PreventRequestForgery::class)
    ->middleware('throttle:120,1')
    ->name('crm.ses.notifications');
