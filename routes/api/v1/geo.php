<?php

use App\Http\Controllers\Api\V1\Admin\CountryController as AdminCountryController;
use App\Http\Controllers\Api\V1\Admin\RegionAccessPolicyController;
use App\Http\Controllers\Api\V1\Admin\RegionChangeRequestController as AdminRegionChangeRequestController;
use App\Http\Controllers\Api\V1\Admin\RegionController as AdminRegionController;
use App\Http\Controllers\Api\V1\Meta\CountryController as MetaCountryController;
use App\Http\Controllers\Api\V1\Meta\LanguageController as MetaLanguageController;
use Illuminate\Support\Facades\Route;

Route::prefix('meta')->group(function (): void {
    Route::get('/countries', [MetaCountryController::class, 'index']);
    Route::get('/countries/{country}/regions', [MetaCountryController::class, 'regions']);
    Route::get('/languages', [MetaLanguageController::class, 'index']);
});

// عمليات الإدارة محمية بالمصادقة والتحقق من الجلسة.
Route::middleware(['auth:sanctum', 'session.valid'])->prefix('admin')->group(function (): void {
    // بيانات الدول والمناطق مرجعية، ومصدر تعديلها هو الـSeeder فقط.
    Route::get('/countries', [AdminCountryController::class, 'index']);
    Route::get('/countries/{country}', [AdminCountryController::class, 'show']);

    Route::get('/regions', [AdminRegionController::class, 'index']);
    Route::get('/regions/{region}', [AdminRegionController::class, 'show']);

    Route::get('/region-policies', [RegionAccessPolicyController::class, 'index']);
    Route::post('/region-policies', [RegionAccessPolicyController::class, 'store']);
    Route::patch('/region-policies/{policy}', [RegionAccessPolicyController::class, 'update']);
    Route::delete('/region-policies/{policy}', [RegionAccessPolicyController::class, 'destroy']);

    Route::get('/region-change-requests', [AdminRegionChangeRequestController::class, 'index']);
    Route::get('/region-change-requests/{request}', [AdminRegionChangeRequestController::class, 'show']);
    Route::patch('/region-change-requests/{request}', [AdminRegionChangeRequestController::class, 'update']);
});
