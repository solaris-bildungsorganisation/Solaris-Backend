<?php

use App\Http\Controllers\Api\V1\Admin\ReportExportController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'session.valid'])
    ->prefix('admin/report-exports')
    ->group(function () {
        Route::get('/', [ReportExportController::class, 'index']);
        Route::post('/', [ReportExportController::class, 'store'])->middleware('mfa.confirmed');
        Route::get('/{export}', [ReportExportController::class, 'show']);
        Route::get('/{export}/download', [ReportExportController::class, 'download']);
    });
