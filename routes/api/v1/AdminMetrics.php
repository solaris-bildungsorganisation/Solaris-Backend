<?php

use App\Http\Controllers\Api\V1\Admin\MetricController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'session.valid'])
    ->prefix('admin')
    ->group(function () {
        Route::get('/metrics', [MetricController::class, 'index']);
    });
