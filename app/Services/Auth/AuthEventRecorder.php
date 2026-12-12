<?php

namespace App\Services\Auth;

use App\Models\AuthEvent;
use App\Models\User;
use App\Models\UserSession;
use Illuminate\Http\Request;

/**
 * SEC-06 — كتابة أحداث الدخول في auth_events (FR-AUTH-024, 026).
 *
 * قواعد ملزمة:
 *  - لا يُخزَّن البريد/الهاتف الخام ولا كلمة المرور ولا رمز OTP ولا أي توكن.
 *  - identifier_hash = HMAC-SHA256 (مفتاح التطبيق) للمعرّف بعد التطبيع: يربط محاولات نفس المعرّف ببعضها
 *    (64 حرفًا كما في البنية الحالية)، ولا يمكن عكسه بقاموس بريد دون مفتاح التطبيق.
 *  - login_succeeded يُكتب فقط بعد اكتمال المصادقة (كلمة المرور، ثم 2FA إن كان مفعّلًا).
 *  - lockout يُكتب مرة واحدة عند بدء القفل (المسار الذي بدأه يحدّده metadata.source).
 */
class AuthEventRecorder
{
    public const LOGIN_FAILED = 'login_failed';

    public const LOGIN_SUCCEEDED = 'login_succeeded';

    public const LOCKOUT = 'lockout';

    public const UNLOCKED = 'unlocked';

    /** أسباب login_failed المسموح بها (لا تحمل أي بيانات من المدخلات). */
    public const REASON_UNKNOWN_IDENTIFIER = 'unknown_identifier';

    public const REASON_INVALID_PASSWORD = 'invalid_password';

    public const REASON_ACCOUNT_LOCKED = 'account_locked';

    public const REASON_ACCOUNT_INACTIVE = 'account_inactive';

    public static function hashIdentifier(string $identifier): string
    {
        return hash_hmac('sha256', mb_strtolower(trim($identifier)), (string) config('app.key'));
    }

    public function loginFailed(?User $user, string $identifier, string $reason, Request $request): void
    {
        $this->write($request, [
            'user_id' => $user?->getKey(),
            'event' => self::LOGIN_FAILED,
            'identifier_hash' => self::hashIdentifier($identifier),
            'metadata' => ['reason' => $reason],
        ]);
    }

    /** @param  string  $method  password | totp | recovery */
    public function loginSucceeded(User $user, UserSession $session, string $method, Request $request): void
    {
        $this->write($request, [
            'user_id' => $user->getKey(),
            'session_id' => $session->getKey(),
            'event' => self::LOGIN_SUCCEEDED,
            'metadata' => ['method' => $method],
        ]);
    }

    /** @param  string  $source  password | two_factor_challenge */
    public function lockout(User $user, string $source, Request $request): void
    {
        $this->write($request, [
            'user_id' => $user->getKey(),
            'event' => self::LOCKOUT,
            'metadata' => [
                'source' => $source,
                'failed_login_count' => (int) $user->failed_login_count,
                'locked_until' => $user->locked_until?->toIso8601String(),
            ],
        ]);
    }

    public function unlocked(User $target, User $actor, array $previous, Request $request): void
    {
        $this->write($request, [
            'user_id' => $target->getKey(),
            'event' => self::UNLOCKED,
            'metadata' => ['unlocked_by' => $actor->uuid] + $previous,
        ]);
    }

    private function write(Request $request, array $attributes): void
    {
        AuthEvent::query()->create($attributes + [
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);
    }
}
