<?php

use App\Http\Controllers\Api\V1\Admin\SystemStatusController;
use Illuminate\Support\Facades\Route;

// ONB-02 — حالة النظام للمسؤولين (dashboard.view داخل المتحكم).
Route::middleware(['auth:sanctum', 'session.valid'])
    ->prefix('admin')
    ->group(function () {
        Route::get('/system/status', SystemStatusController::class);
    });
