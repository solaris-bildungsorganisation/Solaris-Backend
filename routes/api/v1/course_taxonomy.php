<?php

use App\Http\Controllers\Api\V1\CourseCategoryController;
use App\Http\Controllers\Api\V1\CourseTaxonomyController;
use App\Http\Controllers\Api\V1\TargetGroupController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| COURSE-04 — Course Taxonomy & Target Groups
|--------------------------------------------------------------------------
*/

// Public routes
Route::get('course-categories', [CourseCategoryController::class, 'publicTree']);
Route::get('target-groups', [TargetGroupController::class, 'publicIndex']);

// Admin + attach routes (auth + session valid)
Route::middleware(['auth:sanctum', 'session.valid'])->group(function () {
    Route::prefix('admin')->group(function () {
        Route::post('course-categories', [CourseCategoryController::class, 'store']);
        Route::patch('course-categories/{courseCategory}', [CourseCategoryController::class, 'update']);
        Route::delete('course-categories/{courseCategory}', [CourseCategoryController::class, 'destroy']);

        Route::post('target-groups', [TargetGroupController::class, 'store']);
        Route::patch('target-groups/{targetGroup}', [TargetGroupController::class, 'update']);
        Route::delete('target-groups/{targetGroup}', [TargetGroupController::class, 'destroy']);
    });

    Route::put('courses/{course}/taxonomy', [CourseTaxonomyController::class, 'attach']);
});
