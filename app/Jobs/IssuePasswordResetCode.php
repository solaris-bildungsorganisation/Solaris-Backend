<?php

namespace App\Jobs;

use App\Models\AuthEvent;
use App\Models\User;
use App\Services\Notifications\NotificationService;
use App\Services\VerificationCodeService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * N-8: البحث عن الحساب وإصدار رمز الاستعادة خارج زمن الطلب،
 * حتى لا يكشف زمن الرد وجود الحساب. تُرسَل المهمة لكل طلب، سواء وُجد الحساب أم لا.
 */
class IssuePasswordResetCode implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $identifier,
        private readonly ?string $ipAddress,
        private readonly ?string $userAgent,
    ) {}

    public function handle(
        VerificationCodeService $verificationCodeService,
        NotificationService $notificationService,
    ): void {
        $user = User::query()->where('email', $this->identifier)->first();
        $channel = 'email';
        $destination = $user?->email;

        if (! $user) {
            $user = User::query()->where('phone', $this->identifier)->first();
            $channel = 'sms';
            $destination = $user?->phone;
        }

        if (! $user) {
            return;
        }

        $issuedCode = $verificationCodeService->issue(
            channel: $channel,
            destination: $destination,
            userId: $user->getKey(),
            ipAddress: $this->ipAddress,
        );

        try {
            $notificationService->send(
                $user,
                'account.password_reset',
                [],
                ['secret' => $issuedCode['code']]
            );
        } catch (Throwable $e) {
            Log::warning('Failed to send password reset code notification.', [
                'user_id' => $user->getKey(),
                'exception' => $e::class,
            ]);
        }

        AuthEvent::query()->create([
            'user_id' => $user->getKey(),
            'event' => 'password_reset_requested',
            'ip_address' => $this->ipAddress,
            'user_agent' => $this->userAgent,
        ]);
    }
}
