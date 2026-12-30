<?php

use App\Http\Controllers\Api\V1\Courses\CourseStaffController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/courses/{course}/staff', [CourseStaffController::class, 'index']);

    Route::post('/courses/{course}/staff', [CourseStaffController::class, 'store']);

    Route::delete('/courses/{course}/staff/{user}', [CourseStaffController::class, 'destroy']);
});
