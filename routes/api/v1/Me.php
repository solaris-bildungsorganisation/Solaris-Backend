<?php

use App\Http\Controllers\Api\V1\Me\PasswordController;
use App\Http\Controllers\Api\V1\Me\RegionChangeRequestController;
use Illuminate\Support\Facades\Route;

Route::prefix('me')->middleware(['auth:sanctum', 'session.valid'])->group(function () {
    Route::put('/password', PasswordController::class)
        ->middleware('throttle:5,1');
    Route::get('/region-change-requests', [RegionChangeRequestController::class, 'index']);
    Route::post('/region-change-requests', [RegionChangeRequestController::class, 'store']);
});
