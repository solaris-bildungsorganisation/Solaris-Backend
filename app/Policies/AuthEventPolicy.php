<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * SEC-06 — مراقبة الأمان (FR-AUTH-024, 026 · NFR-SEC).
 * الصلاحية auth_events.view (S): النطاق العام يرى كل الأحداث، ومسؤول الدولة/المنطقة يرى أحداث
 * المستخدمين داخل نطاقه فقط (الفلترة في SecurityMonitoringService عبر ScopeGuard::visibleTo).
 */
class AuthEventPolicy
{
    public const PERMISSION = 'auth_events.view';

    /** GET /admin/security/events */
    public function viewAny(User $user): Response
    {
        return ScopeGuard::authorize($user, self::PERMISSION);
    }

    /** GET /admin/security/summary */
    public function viewSummary(User $user): Response
    {
        return ScopeGuard::authorize($user, self::PERMISSION);
    }

    /** GET /admin/security/locked-accounts */
    public function viewLockedAccounts(User $user): Response
    {
        return ScopeGuard::authorize($user, self::PERMISSION);
    }
}
