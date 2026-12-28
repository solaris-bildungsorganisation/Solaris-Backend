<?php

namespace App\Services;

use App\Models\VerificationCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class VerificationCodeService
{
    private const PURPOSE = 'password_reset';

    /** AUTH-09 (FR-AUTH-011): رموز تفعيل البريد. */
    public const PURPOSE_EMAIL_VERIFICATION = 'email_verification';

    private const MAX_ATTEMPTS = 5;

    private const CODE_LENGTH = 6;

    /**
     * إصدار رمز تحقق. الـ purpose الافتراضي password_reset (سلوك الموجود لا يتغير)؛
     * AUTH-09 يمرر email_verification صراحةً.
     *
     * @return array{verificationCode: VerificationCode, code: string}
     */
    public function issue(
        string $channel,
        string $destination,
        ?int $userId = null,
        ?string $ipAddress = null,
        string $purpose = self::PURPOSE,
    ): array {
        $code = (string) random_int(
            10 ** (self::CODE_LENGTH - 1),
            (10 ** self::CODE_LENGTH) - 1,
        );

        $codeHash = Hash::make($code);

        $verificationCode = DB::transaction(function () use ($channel, $destination, $userId, $ipAddress, $codeHash, $purpose): VerificationCode {
            // R05-04: إصدار رمز جديد يلغي الرموز السابقة، فلا تتراكم محاولات التخمين.
            if ($userId !== null) {
                VerificationCode::query()
                    ->where('user_id', $userId)
                    ->where('purpose', $purpose)
                    ->usable()
                    ->update(['consumed_at' => now()]);
            }

            return VerificationCode::query()->create([
                'user_id' => $userId,
                'channel' => $channel,
                'destination' => $destination,
                'purpose' => $purpose,
                'code_hash' => $codeHash,
                'max_attempts' => self::MAX_ATTEMPTS,
                'expires_at' => now()->addMinutes(10),
                'ip_address' => $ipAddress,
            ]);
        }, attempts: 3);

        return [
            'verificationCode' => $verificationCode,
            'code' => $code,
        ];
    }

    public function verify(VerificationCode $verificationCode, string $code): bool
    {
        return DB::transaction(function () use ($verificationCode, $code): bool {
            $lockedCode = VerificationCode::query()
                ->whereKey($verificationCode->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedCode || ! in_array($lockedCode->purpose, [self::PURPOSE, self::PURPOSE_EMAIL_VERIFICATION], true)) {
                return false;
            }

            if (
                $lockedCode->consumed_at !== null
                || ! $lockedCode->expires_at->isFuture()
                || $lockedCode->attempts >= $lockedCode->max_attempts
            ) {
                return false;
            }

            if (! Hash::check($code, $lockedCode->code_hash)) {
                $lockedCode->attempts++;

                if ($lockedCode->attempts >= $lockedCode->max_attempts) {
                    $lockedCode->consumed_at = now();
                }

                $lockedCode->save();

                return false;
            }

            $lockedCode->consumed_at = now();
            $lockedCode->save();

            return true;
        });
    }
}
