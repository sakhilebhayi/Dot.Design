<?php

// EA-3 E-08: the person's own notifications. Loaded from routes/web.php (inside the auth group). Define routes only (route:cache).

use App\Http\Controllers\Studio\NotificationController;
use Illuminate\Support\Facades\Route;

Route::get('design/notifications', [NotificationController::class, 'index'])->name('design.notifications.index');
Route::get('design/notifications/{id}/open', [NotificationController::class, 'open'])->name('design.notifications.open');
Route::post('design/notifications/read-all', [NotificationController::class, 'readAll'])->name('design.notifications.read-all');
