<?php

namespace App\Services;

use App\Models\VerificationCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class VerificationCodeService
{
    private const PURPOSE = 'password_reset';

    private const MAX_ATTEMPTS = 5;

    private const CODE_LENGTH = 6;

    /**
     * @return array{verificationCode: VerificationCode, code: string}
     */
    public function issue(
        string $channel,
        string $destination,
        ?int $userId = null,
        ?string $ipAddress = null,
    ): array {
        $code = (string) random_int(
            10 ** (self::CODE_LENGTH - 1),
            (10 ** self::CODE_LENGTH) - 1,
        );

        $codeHash = Hash::make($code);

        $verificationCode = DB::transaction(function () use ($channel, $destination, $userId, $ipAddress, $codeHash): VerificationCode {
            // R05-04: إصدار رمز جديد يلغي الرموز السابقة، فلا تتراكم محاولات التخمين.
            if ($userId !== null) {
                VerificationCode::query()
                    ->where('user_id', $userId)
                    ->where('purpose', self::PURPOSE)
                    ->usable()
                    ->update(['consumed_at' => now()]);
            }

            return VerificationCode::query()->create([
                'user_id' => $userId,
                'channel' => $channel,
                'destination' => $destination,
                'purpose' => self::PURPOSE,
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

            if (! $lockedCode || $lockedCode->purpose !== self::PURPOSE) {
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
