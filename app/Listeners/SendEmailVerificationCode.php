<?php

namespace App\Listeners;

use App\Events\UserRegistered;
use App\Services\Notifications\NotificationService;
use App\Services\VerificationCodeService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * AUTH-09 (FR-AUTH-011) — إرسال رمز تفعيل البريد تلقائيًا بعد التسجيل
 * عبر NotificationService الموجود (نوع account.verification_code المزروع مسبقًا).
 *
 * الإرسال لا يعطّل التسجيل: أي فشل يُسجَّل warning فقط (نفس نهج
 * SendAccountStatusChangedNotification).
 */
class SendEmailVerificationCode
{
    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly VerificationCodeService $verificationCodeService,
    ) {}

    public function handle(UserRegistered $event): void
    {
        $user = $event->user;

        // لا رمز لحساب بلا بريد أو بريده مفعّل مسبقًا.
        if (! $user->email || $user->email_verified_at !== null) {
            return;
        }

        // إبطال أي رمز سابق غير مستهلك قبل الإصدار (سلوك موحد مع المسار اليدوي).
        $user->verificationCodes()
            ->where('purpose', VerificationCodeService::PURPOSE_EMAIL_VERIFICATION)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $issuedCode = $this->verificationCodeService->issue(
            channel: 'email',
            destination: $user->email,
            userId: $user->getKey(),
            purpose: VerificationCodeService::PURPOSE_EMAIL_VERIFICATION,
        );

        try {
            $this->notificationService->send(
                $user,
                'account.verification_code',
                [],
                ['secret' => $issuedCode['code']],
            );
        } catch (Throwable $e) {
            Log::warning('Failed to send email verification code notification.', [
                'user_id' => $user->getKey(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
