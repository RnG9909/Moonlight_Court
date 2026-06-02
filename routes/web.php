<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect('/admin');
});

// Any unmatched URL falls back to the admin panel.
// Filament's auth middleware will bounce unauthenticated users to /admin/login.
Route::fallback(function () {
    return redirect('/admin');
});