<?php

// R-45 privacy routes. Loaded from routes/web.php (inside the auth group). Define routes only (route:cache).

use App\Http\Controllers\Studio\DeleteAccountController;
use App\Http\Controllers\Studio\MyDataController;
use Illuminate\Support\Facades\Route;

Route::get('design/settings/my-data', [MyDataController::class, 'download'])->middleware('throttle:design-exports')->name('design.settings.my-data');

// EA-1 D-01: self-service deletion confirmed by the account's email address (works for InfoDot sign-in, which has no password here).
Route::delete('design/settings/account', [DeleteAccountController::class, 'destroy'])->middleware('throttle:6,1')->name('design.settings.delete-account');
