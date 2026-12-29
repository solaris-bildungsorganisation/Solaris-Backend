<?php

use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Org\OrganizationStatsController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'session.valid'])->group(function () {
    Route::get('/admin/dashboard', DashboardController::class);
    Route::get('/organizations/{organization}/stats', OrganizationStatsController::class);
});



