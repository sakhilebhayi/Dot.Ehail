<?php

// R-46 security and privacy routes, loaded from routes/web.php (auth group). Routes only: limiters and the
// ehail.recent-auth alias live in EhailSecurityServiceProvider (route:cache). docs/R46_PRIVACY.md.

use App\Http\Controllers\Security\AccountSettingsController;
use App\Http\Controllers\Security\PersonalDataController;
use Illuminate\Support\Facades\Route;

Route::get('/account/data-export', [PersonalDataController::class, 'export'])
    ->middleware(['throttle:ehail-data-export', 'ehail.recent-auth'])
    ->name('account.data-export');

// EA-4 (U-01, D-04): account and sign-in for InfoDot-signed-in people, who have no local password to confirm.
Route::get('/account/settings', [AccountSettingsController::class, 'show'])->name('account.settings');
Route::post('/account/sessions/sign-out-others', [AccountSettingsController::class, 'signOutOthers'])
    ->middleware(['throttle:ehail-data-export', 'ehail.recent-auth'])->name('account.sign-out-others');
Route::post('/account/close', [AccountSettingsController::class, 'close'])
    ->middleware(['throttle:ehail-data-export', 'ehail.recent-auth'])->name('account.close');
