<?php

use App\Http\Controllers\Api\V1\Admin\AccountTypeRequestController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/account-type-requests')
    ->middleware(['auth:sanctum', 'session.valid'])
    ->name('admin.account-type-requests.')
    ->group(function () {
        Route::get('/', [AccountTypeRequestController::class, 'index'])
            ->name('index');
        Route::get('/{request}', [AccountTypeRequestController::class, 'show'])
            ->name('show');
        Route::post('/{request}/start-review', [AccountTypeRequestController::class, 'startReview'])
            ->name('start-review');
        Route::post('/{request}/decide', [AccountTypeRequestController::class, 'decide'])
            ->name('decide');
    });
