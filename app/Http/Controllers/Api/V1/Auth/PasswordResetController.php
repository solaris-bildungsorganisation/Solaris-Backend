<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Models\AuthEvent;
use App\Models\PasswordHistory;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\Notifications\NotificationService;
use App\Services\SessionService;
use App\Services\VerificationCodeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;
use Throwable;

class PasswordResetController extends Controller
{
    #[OA\Post(
        path: '/v1/auth/password/forgot',
        summary: 'طلب استعادة كلمة المرور وإرسال رمز التحقق',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['identifier'],
                properties: [
                    new OA\Property(
                        property: 'identifier',
                        type: 'string',
                        description: 'البريد الإلكتروني أو رقم الهاتف',
                        example: 'user@example.com'
                    ),
                ],
                examples: [
                    'arabic' => new OA\Examples(
                        example: 'arabic',
                        summary: 'طلب استعادة كلمة المرور (عربي)',
                        value: [
                            'identifier' => 'user@example.com',
                        ]
                    ),
                    'english' => new OA\Examples(
                        example: 'english',
                        summary: 'Forgot password request (English)',
                        value: [
                            'identifier' => 'user@example.com',
                        ]
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 202,
                description: 'إذا كانت البيانات صحيحة، سيتم إرسال رمز استعادة كلمة المرور.',
                content: new OA\JsonContent(
                    required: ['message'],
                    properties: [
                        new OA\Property(
                            property: 'message',
                            type: 'string',
                            example: 'إذا كانت البيانات صحيحة، سيتم إرسال رمز استعادة كلمة المرور.'
                        ),
                    ],
                    example: ['message' => 'إذا كانت البيانات صحيحة، سيتم إرسال رمز استعادة كلمة المرور.']
                )
            ),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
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
                        'exception' => $e::class,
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

    #[OA\Post(
        path: '/v1/auth/password/reset',
        summary: 'إتمام إعادة تعيين كلمة المرور باستخدام الرمز',
        tags: ['Auth'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['identifier', 'code', 'password', 'password_confirmation'],
                properties: [
                    new OA\Property(property: 'identifier', type: 'string', example: 'user@example.com'),
                    new OA\Property(property: 'code', type: 'string', example: '123456'),
                    new OA\Property(property: 'password', type: 'string', format: 'password', example: 'NewStrongPassword123!'),
                    new OA\Property(property: 'password_confirmation', type: 'string', format: 'password', example: 'NewStrongPassword123!'),
                ],
                examples: [
                    'arabic' => new OA\Examples(
                        example: 'arabic',
                        summary: 'إعادة تعيين كلمة المرور (عربي)',
                        value: [
                            'identifier' => 'user@example.com',
                            'code' => '123456',
                            'password' => 'NewStrongPassword123!',
                            'password_confirmation' => 'NewStrongPassword123!',
                        ]
                    ),
                    'english' => new OA\Examples(
                        example: 'english',
                        summary: 'Reset password request (English)',
                        value: [
                            'identifier' => 'user@example.com',
                            'code' => '123456',
                            'password' => 'NewStrongPassword123!',
                            'password_confirmation' => 'NewStrongPassword123!',
                        ]
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'تمت إعادة تعيين كلمة المرور بنجاح.',
                content: new OA\JsonContent(
                    required: ['message'],
                    properties: [
                        new OA\Property(
                            property: 'message',
                            type: 'string',
                            example: 'تمت إعادة تعيين كلمة المرور بنجاح.'
                        ),
                    ],
                    example: ['message' => 'تمت إعادة تعيين كلمة المرور بنجاح.']
                )
            ),

new OA\Response(
    response: 422,
    description: 'فشل التحقق من البيانات أو تعذر إعادة تعيين كلمة المرور.',
    content: new OA\JsonContent(
        oneOf: [
            new OA\Schema(
                ref: '#/components/schemas/ValidationError'
            ),
            new OA\Schema(
                type: 'object',
                required: ['message'],
                properties: [
                    new OA\Property(
                        property: 'message',
                        type: 'string',
                        example: 'تعذر إعادة تعيين كلمة المرور بالبيانات المقدمة.'
                    ),
                ]
            ),
        ],
        examples: [
            new OA\Examples(
                example: 'validation_error',
                summary: 'بيانات غير صالحة',
                value: [
                    'message' => 'The given data was invalid.',
                    'errors' => [
                        'password' => ['The password confirmation does not match.'],
                    ],
                ]
            ),
            new OA\Examples(
                example: 'reset_failed',
                summary: 'تعذر إعادة تعيين كلمة المرور',
                value: [
                    'message' => 'تعذر إعادة تعيين كلمة المرور بالبيانات المقدمة.',
                ]
            ),
        ]
    )
),

            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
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
