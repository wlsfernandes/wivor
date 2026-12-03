<?php

use Illuminate\Support\Facades\Auth;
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
Route::middleware(['signed', 'throttle:30,1'])->group(function () {
    Route::get('/crm/unsubscribe/{recipient}', [CrmUnsubscribeController::class, 'show'])->name('crm.unsubscribe');
    Route::post('/crm/unsubscribe/{recipient}', [CrmUnsubscribeController::class, 'store'])
        ->withoutMiddleware(PreventRequestForgery::class)
        ->name('crm.unsubscribe.store');
});
