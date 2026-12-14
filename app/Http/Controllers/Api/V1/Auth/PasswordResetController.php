<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\AuthEvent;
use App\Models\PasswordHistory;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\SessionService;
use App\Services\VerificationCodeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Services\Notifications\NotificationService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
class PasswordResetController extends Controller
{
    public function __invoke(
        ForgotPasswordRequest $request,
        VerificationCodeService $verificationCodeService,
    ) {
        $identifier = $request->string('identifier')->toString();
        $user = User::query()->where('email', $identifier)->first();
        $channel = 'email';
        $destination = $user?->email;

        if (! $user) {
            $user = User::query()->where('phone', $identifier)->first();
            $channel = 'sms';
            $destination = $user?->phone;
        }

        if ($user) {
            $issuedCode = $verificationCodeService->issue(
                channel: $channel,
                destination: $destination,
                userId: $user->getKey(),
                ipAddress: $request->ip(),
            );

    if ($destination) {
    try {
        app(NotificationService::class)->send(
            $user,
            'account.password_reset',
            [],
            ['secret' => $issuedCode['code']]
        );
    } catch (Throwable $e) {
        Log::warning('Failed to send password reset code notification.', [
            'user_id' => $user->getKey(),
            'error' => $e->getMessage(),
        ]);
    }
}

            AuthEvent::query()->create([
                'user_id' => $user->getKey(),
                'event' => 'password_reset_requested',
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json([
            'message' => 'إذا كانت البيانات صحيحة، سيتم إرسال رمز استعادة كلمة المرور.',
        ], 202);
    }

    public function reset(ResetPasswordRequest $request,
    VerificationCodeService $verificationCodeService,
    SessionService $sessionService,
    NotificationService $notificationService,
) {
        $identifier = $request->string('identifier')->toString();
        $user = User::query()->where('email', $identifier)->first();
        $channel = 'email';
        $destination = $user?->email;

        if (! $user) {
            $user = User::query()->where('phone', $identifier)->first();
            $channel = 'sms';
            $destination = $user?->phone;
        }

        $verificationCode = $user
            ? VerificationCode::query()
                ->where('user_id', $user->getKey())
                ->where('purpose', 'password_reset')
                ->where('channel', $channel)
                ->where('destination', $destination)
                ->usable()
                ->latest('created_at')
                ->first()
            : null;

        $newPassword = $request->string('password')->toString();
        $dummyHash = $this->dummyPasswordHash();

        $recentHistories = ($user && $verificationCode)
            ? PasswordHistory::query()
                ->where('user_id', $user->getKey())
                ->latest('created_at')
                ->latest('id')
                ->limit(5)
                ->get()
            : collect();

        $isPasswordReused = false;

        // فحص كلمة المرور الحالية (1 من 6)
        $currentPasswordHash = ($user && $verificationCode)
            ? $user->getRawOriginal('password')
            : $dummyHash;

        if (Hash::check($newPassword, $currentPasswordHash)) {
            $isPasswordReused = true;
        }

        // فحص كلمات المرور السابقة في التاريخ (5 من 6) - إجمالي الفحوص = 6 دائماً
        for ($i = 0; $i < 5; $i++) {
            $historyHash = ($user && $verificationCode && isset($recentHistories[$i]))
                ? $recentHistories[$i]->password_hash
                : $dummyHash;

            if (Hash::check($newPassword, $historyHash)) {
                $isPasswordReused = true;
            }
        }



        if (! $user || ! $verificationCode) {
            return $this->invalidResetResponse();
        }

        try {
    $updated = DB::transaction(function () use (
        $request,
        $user,
        $verificationCode,
        $verificationCodeService,
        $newPassword,
        $isPasswordReused
    ): bool {
        // قفل سجل الرمز لمنع استخدامه بالتزامن من طلب آخر.
        $lockedVerificationCode = VerificationCode::query()
            ->whereKey($verificationCode->getKey())
            ->lockForUpdate()
            ->first();

        if (! $lockedVerificationCode) {
            return false;
        }

        // التحقق من الرمز باستخدام الخدمة الحالية.
        if (! $verificationCodeService->verify(
            $lockedVerificationCode,
            $request->string('code')->toString()
        )) {
            return false;
        }

        // التراجع عن استهلاك الرمز إذا كانت كلمة المرور مستخدمة سابقاً.
        if ($isPasswordReused) {
            throw new \DomainException('password_reused');
        }

        PasswordHistory::query()->create([
            'user_id' => $user->getKey(),
            'password_hash' => $user->getRawOriginal('password'),
        ]);

        $user->forceFill([
            'password' => $newPassword,
            'password_changed_at' => now(),
            'must_change_password' => false,
            'failed_login_count' => 0,
            'locked_until' => null,
        ])->save();

        AuthEvent::query()->create([
            'user_id' => $user->getKey(),
            'event' => 'password_reset_completed',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return true;
    });
} catch (\DomainException $exception) {
    if ($exception->getMessage() !== 'password_reused') {
        throw $exception;
    }

    return $this->invalidResetResponse();
}

        if (! $updated) {
            return $this->invalidResetResponse();
        }
$sessionService->revokeAllExcept($user, null, null, 'password_changed');
try {
    $notificationService->send($user, 'security.password_changed');
} catch (Throwable $exception) {
    Log::warning('Failed to send password changed notification.', [
        'user_id' => $user->getKey(),
    ]);
}

return response()->json([
    'message' => 'تمت إعادة تعيين كلمة المرور بنجاح.',
]);
    }



    private function invalidResetResponse()
    {
        return response()->json([
            'message' => 'تعذر إعادة تعيين كلمة المرور بالبيانات المقدمة.',
        ], 422);
    }

    /**
     * NV2: hash لقيمة عشوائية بنفس خوارزمية وكلفة كلمات المرور الحالية، يُحسب مرة واحدة ويُخزَّن،
     * لموازنة زمن الفحص ومنع هجمات التوقيت Side-Channel.
     */
    private function dummyPasswordHash(): string
    {
        $driver = (string) config('hashing.driver', 'bcrypt');
        $cost = (string) config("hashing.{$driver}.rounds", config("hashing.{$driver}.memory", ''));

        return Cache::rememberForever(
            "auth:password_reset:dummy_password_hash:{$driver}:{$cost}",
            fn () => Hash::make(Str::random(40)),
        );
    }
}
