<?php

use App\Http\Controllers\Api\V1\Admin\OrganizationStatusController;
use App\Http\Controllers\Api\V1\Admin\OrganizationVerificationController;
use App\Http\Controllers\Api\V1\Org\OrganizationController;
use App\Http\Controllers\Api\V1\Org\OrganizationMemberController;
use App\Http\Controllers\Api\V1\Org\OrganizationInvitationController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'session.valid'])->group(function () {
    Route::get('/organizations', [OrganizationController::class, 'index']);
    Route::post('/organizations', [OrganizationController::class, 'store']);
    Route::get('/organizations/{organization}', [OrganizationController::class, 'show']);
    Route::patch('/organizations/{organization}', [OrganizationController::class, 'update']);
    Route::get('/me/organizations', [OrganizationController::class, 'mine']);

    Route::patch('/admin/organizations/{organization}/status', OrganizationStatusController::class);
    Route::post('/admin/organizations/{organization}/verify', OrganizationVerificationController::class);
});
Route::middleware(['auth:sanctum', 'session.valid'])->group(function () {
    Route::get('/organizations/{organization}/members', [OrganizationMemberController::class, 'index']);

    Route::patch('/organizations/{organization}/members/{membership}', [OrganizationMemberController::class, 'update']);

    Route::delete('/organizations/{organization}/members/{membership}', [OrganizationMemberController::class, 'destroy']);

    Route::post('/organizations/{organization}/leave', [OrganizationMemberController::class, 'leave']);
});
// Organization Invitations
Route::middleware(['auth:sanctum', 'session.valid'])->group(function () {

    // إنشاء دعوة
    Route::post('/organizations/{organization}/invitations', [OrganizationInvitationController::class, 'store']);

    // عرض دعوات المؤسسة
    Route::get('/organizations/{organization}/invitations', [OrganizationInvitationController::class, 'index']);

    // إلغاء دعوة
    Route::delete('/organizations/{organization}/invitations/{invitation}', [OrganizationInvitationController::class, 'destroy']);

    // قبول دعوة
    Route::post('/invitations/accept', [OrganizationInvitationController::class, 'accept']);});

// معاينة الدعوة - بدون تسجيل دخول
Route::get('/invitations/{token}', [OrganizationInvitationController::class, 'show']);
