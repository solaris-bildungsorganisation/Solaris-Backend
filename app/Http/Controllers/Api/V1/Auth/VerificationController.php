<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\VerifyEmailRequest;
use App\Models\AuthEvent;
use App\Models\User;
use App\Models\VerificationCode;
use App\Services\Notifications\NotificationService;
use App\Services\VerificationCodeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Attributes as OA;
use Throwable;

/**
 * AUTH-09 (FR-AUTH-011) — تفعيل الحساب عبر رمز يُرسل للبريد.
 *
 * قواعد ملزمة من البطاقة:
 *  - الرمز 6 خانات، يُخزَّن hash فقط، صلاحيته 10 دقائق، 5 محاولات فاشلة كحد أقصى، ويُستهلك مرة واحدة.
 *  - إصدار رمز جديد يبطل السابق (آخر رمز usable فقط).
 *  - حد إرسال 3 رموز / 10 دقائق لكل مستخدم → 429 عند التجاوز.
 *  - الحساب المفعّل مسبقًا → 409 (إرسالًا وتأكيدًا).
 *  - النجاح يضبط email_verified_at ويكتب حدث email_verified في auth_events + activity_log.
 */
class VerificationController extends Controller
{
    /** AUTH-09: أقصى عدد رموز للمستخدم الواحد داخل نافذة الإرسال. */
    public const SEND_LIMIT = 3;

    /** AUTH-09: نافذة الإرسال بالدقائق. */
    public const SEND_WINDOW_MINUTES = 10;

    public function __construct(
        private readonly NotificationService $notificationService,
        private readonly VerificationCodeService $verificationCodeService,
    ) {}

    #[OA\Post(
        path: '/v1/auth/email/verification/send',
        tags: ['Auth'],
        summary: 'AUTH-09: إرسال رمز تفعيل البريد (3 رموز/10 دقائق)',
        security: [['sanctum' => []]],
        responses: [
            new OA\Response(response: 200, description: 'تم إرسال الرمز'),
            new OA\Response(response: 401, description: 'غير مصرح'),
            new OA\Response(response: 409, description: 'البريد مفعّل مسبقًا'),
            new OA\Response(response: 429, description: 'تجاوز حد الإرسال (3/10 دقائق)'),
        ]
    )]
    public function send(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json([
                'message' => 'هذا البريد مفعّل مسبقًا.',
            ], 409);
        }

        if (! $user->email) {
            return response()->json([
                'message' => 'لا يوجد بريد إلكتروني مرتبط بالحساب لتفعيله.',
            ], 422);
        }

        // AUTH-09: حد الإرسال 3 رموز داخل نافذة 10 دقائق (لهذا المستخدم فقط).
        $recentSends = VerificationCode::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', VerificationCodeService::PURPOSE_EMAIL_VERIFICATION)
            ->where('created_at', '>=', now()->subMinutes(self::SEND_WINDOW_MINUTES))
            ->count();

        if ($recentSends >= self::SEND_LIMIT) {
            return response()->json([
                'message' => 'طلبت رموزًا أكثر من المعدل المسموح، حاول بعد قليل.',
            ], 429);
        }

        // إصدار رمز جديد يبطل أي رمز سابق غير مستهلك لنفس الغرض.
        VerificationCode::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', VerificationCodeService::PURPOSE_EMAIL_VERIFICATION)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        $issuedCode = $this->verificationCodeService->issue(
            channel: 'email',
            destination: $user->email,
            userId: $user->getKey(),
            ipAddress: $request->ip(),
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

        AuthEvent::query()->create([
            'user_id' => $user->getKey(),
            'event' => 'email_verification_requested',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return response()->json([
            'message' => 'تم إرسال رمز التفعيل إلى بريدك الإلكتروني.',
        ]);
    }

    #[OA\Post(
        path: '/v1/auth/email/verify',
        tags: ['Auth'],
        summary: 'AUTH-09: تأكيد رمز تفعيل البريد',
        security: [['sanctum' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['code'],
                properties: [
                    new OA\Property(property: 'code', type: 'string', example: '428193'),
                ]
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'تم التفعيل بنجاح'),
            new OA\Response(response: 401, description: 'غير مصرح'),
            new OA\Response(response: 409, description: 'البريد مفعّل مسبقًا'),
            new OA\Response(response: 422, description: 'رمز غير صحيح/منتهي/مقفل'),
        ]
    )]
    public function verify(VerifyEmailRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->email_verified_at !== null) {
            return response()->json([
                'message' => 'هذا البريد مفعّل مسبقًا.',
            ], 409);
        }

        // آخر رمز usable فقط (إصدار جديد يبطل القديم).
        $verificationCode = VerificationCode::query()
            ->where('user_id', $user->getKey())
            ->where('purpose', VerificationCodeService::PURPOSE_EMAIL_VERIFICATION)
            ->where('channel', 'email')
            ->where('destination', $user->email)
            ->usable()
            ->latest('created_at')
            ->first();

        if (! $verificationCode) {
            return $this->invalidCodeResponse();
        }

        if (! $this->verificationCodeService->verify($verificationCode, $request->string('code')->toString())) {
            return $this->invalidCodeResponse();
        }

        $user->forceFill(['email_verified_at' => now()])->save();

        // AUTH-09: حدث دخول/أمان + سجل تدقيق (spatie) للفعل الحساس.
        AuthEvent::query()->create([
            'user_id' => $user->getKey(),
            'event' => 'email_verified',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        activity('account.verification')
            ->causedBy($user)
            ->performedOn($user)
            ->withProperties(['email' => $user->email])
            ->log('email_verified');

        return response()->json([
            'message' => 'تم تفعيل حسابك بنجاح.',
        ]);
    }

    private function invalidCodeResponse(): JsonResponse
    {
        return response()->json([
            'message' => 'رمز التفعيل غير صحيح أو منتهي الصلاحية.',
        ], 422);
    }
}
