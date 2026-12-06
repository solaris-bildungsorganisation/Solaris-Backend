<?php

use App\Http\Controllers\Api\V1\Admin\SecurityMonitoringController;
use Illuminate\Support\Facades\Route;

/*
 * SEC-06 — مراقبة الأمان وفك القفل.
 * القراءة: auth_events.view ضمن النطاق (AuthEventPolicy).
 * فك القفل: users.update_status (S, MFA) — UserPolicy::unlock + mfa.confirmed.
 */
Route::middleware(['auth:sanctum', 'session.valid'])->group(function () {
    Route::prefix('admin/security')->group(function () {
        Route::get('events', [SecurityMonitoringController::class, 'events']);
        Route::get('summary', [SecurityMonitoringController::class, 'summary']);
        Route::get('locked-accounts', [SecurityMonitoringController::class, 'lockedAccounts']);
    });

    Route::post('admin/users/{user}/unlock', [SecurityMonitoringController::class, 'unlock'])
        ->middleware('mfa.confirmed');
});
