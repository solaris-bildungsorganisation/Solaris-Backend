<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserSession;
use App\Services\Notifications\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\NewAccessToken;
use Throwable;

class SessionService
{
    public function start(User $user, NewAccessToken $token, Request $request): UserSession
    {
        return $user->sessions()->create([
            'personal_access_token_id' => $token->accessToken->id,
            'device_name' => $request->input('device_name'),
            'platform' => $request->input('platform'),
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'last_activity_at' => now(),
            'expires_at' => $token->accessToken->expires_at
    ?? now()->addDays((int) config('solaris.session_lifetime_days', 30)),
        ]);
    }

    /** هل هذا الجهاز (user agent) جديد على المستخدم خلال آخر 30 يومًا؟ يُستدعى قبل start(). */
    public function isNewDevice(User $user, Request $request): bool
    {
        return ! $user->sessions()
            ->where('user_agent', $request->userAgent())
            ->where('created_at', '>=', now()->subDays(30))
            ->exists();
    }

    /** إشعار security.new_login — فشل الإشعار لا يُفشل تسجيل الدخول. */
    public function notifyNewLogin(User $user): void
    {
        try {
            app(NotificationService::class)->send($user, 'security.new_login');
        } catch (Throwable $e) {
            Log::warning('Failed to send new login notification.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** جلسة التوكن الحالي للطلب (null للتوكنات القديمة قبل نظام الجلسات). */
    public function current(User $user): ?UserSession
    {
        $tokenId = $user->currentAccessToken()?->id;

        return $tokenId
            ? $user->sessions()->where('personal_access_token_id', $tokenId)->first()
            : null;
    }

    public function revoke(UserSession $session, ?User $by, string $reason): void
    {
        DB::transaction(function () use ($session, $by, $reason) {
            $session->accessToken?->delete();
            $session->forceFill([
                'revoked_at' => now(),
                'revoked_by' => $by?->id,
                'revoke_reason' => $reason,
            ])->save();
        });
    }

    public function revokeAllExcept(User $user, ?UserSession $keep, ?User $by, string $reason): void
    {
        $user->sessions()->whereNull('revoked_at')
            ->when($keep, fn ($q) => $q->where('id', '!=', $keep->id))
            ->get()
            ->each(fn (UserSession $session) => $this->revoke($session, $by, $reason));
    }
    public function revokeAll(User $user, ?User $by, string $reason = 'security'): void
    {
        $this->revokeAllExcept($user, null, $by, $reason);
    }
}
