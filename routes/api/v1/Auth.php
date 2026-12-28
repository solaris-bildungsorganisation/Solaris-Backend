<?php

use App\Http\Controllers\Api\V1\Auth\LoginController;
use App\Http\Controllers\Api\V1\Auth\LogoutController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use App\Http\Controllers\Api\V1\Auth\RegisterController;
use App\Http\Controllers\Api\V1\Auth\VerificationController;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/register', RegisterController::class)
        ->middleware('throttle:auth-register');

    Route::post('/login', LoginController::class)
        ->middleware('throttle:login-auth');

    Route::post('/password/forgot', PasswordResetController::class)
        ->middleware('throttle:code-auth');

    Route::post('/password/reset', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:code-auth');
    Route::post('/logout', LogoutController::class)
        ->middleware('auth:sanctum');

    // AUTH-09 (FR-AUTH-011): تفعيل الحساب عبر رمز بريدي.
    Route::post('/email/verification/send', [VerificationController::class, 'send'])
        ->middleware(['auth:sanctum', 'throttle:code-auth']);

    Route::post('/email/verify', [VerificationController::class, 'verify'])
        ->middleware(['auth:sanctum', 'throttle:code-auth']);
});
