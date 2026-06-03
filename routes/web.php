<?php

use App\Http\Controllers\Auth\GoogleOAuthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/admin');
});

/*
 |--------------------------------------------------------------------------
 | Google OAuth — connect a logged-in admin's Google account
 |--------------------------------------------------------------------------
 |
 | Auth-gated. The redirect generates a state token; the callback validates
 | it and exchanges the code for an access + refresh token.
 |
 | The redirect URI registered in Google Cloud Console must be exactly:
 |   {APP_URL}/auth/google/callback
 */
Route::middleware(['web', 'auth'])->group(function () {
    Route::get('/auth/google/redirect', [GoogleOAuthController::class, 'redirect'])
        ->name('google.redirect');
    Route::get('/auth/google/callback', [GoogleOAuthController::class, 'callback'])
        ->name('google.callback');
    Route::post('/auth/google/disconnect', [GoogleOAuthController::class, 'disconnect'])
        ->name('google.disconnect');
});

// Any unmatched URL falls back to the admin panel.
// Filament's auth middleware will bounce unauthenticated users to /admin/login.
Route::fallback(function () {
    return redirect('/admin');
});