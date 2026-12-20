<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Services\Auth\AuthEventRecorder;
use App\Services\Auth\TwoFactorChallengeService;
use App\Services\Auth\TwoFactorService;
use App\Services\SessionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class LoginController extends Controller
{
    #[OA\Post(
        path: '/v1/auth/login',
        tags: ['Auth'],
        summary: 'تسجيل الدخول وإصدار Sanctum token',
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['identifier', 'password'],
                properties: [
                    new OA\Property(
                        property: 'identifier',
                        type: 'string',
                        description: 'البريد الإلكتروني أو رقم الهاتف',
                        example: 'user@example.com'
                    ),
                    new OA\Property(
                        property: 'password',
                        type: 'string',
                        format: 'password',
                        example: 'secret123'
                    ),
                ],
                examples: [
                    'arabic' => new OA\Examples(
                        example: 'arabic',
                        summary: 'تسجيل الدخول (عربي)',
                        value: [
                            'identifier' => 'user@example.com',
                            'password' => 'secret123',
                        ]
                    ),
                    'english' => new OA\Examples(
                        example: 'english',
                        summary: 'Login request (English)',
                        value: [
                            'identifier' => 'user@example.com',
                            'password' => 'secret123',
                        ]
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'نجاح تسجيل الدخول، إما بإصدار التوكن مباشرة أو بإرجاع تحدي المصادقة الثنائية.',
                content: new OA\JsonContent(
                    oneOf: [
                        new OA\Schema(
                            type: 'object',
                            required: ['message', 'token_type', 'access_token', 'data'],
                            properties: [
                                new OA\Property(property: 'message', type: 'string', example: '.تم تسجيل الدخول بنجاح'),
                                new OA\Property(property: 'token_type', type: 'string', example: 'Bearer'),
                                new OA\Property(property: 'access_token', type: 'string', example: '1|abc...'),
                                new OA\Property(
                                    property: 'data',
                                    type: 'object',
                                    properties: [
                                        new OA\Property(property: 'uuid', type: 'string', example: '9b1c...'),
                                        new OA\Property(property: 'first_name', type: 'string', example: 'Ahmad'),
                                        new OA\Property(property: 'last_name', type: 'string', example: 'Ali'),
                                        new OA\Property(property: 'display_name', type: 'string', nullable: true, example: 'Ahmad Ali'),
                                        new OA\Property(property: 'email', type: 'string', nullable: true, example: 'user@example.com'),
                                        new OA\Property(property: 'phone', type: 'string', nullable: true, example: null),
                                    ]
                                ),
                            ]
                        ),
                        new OA\Schema(
                            type: 'object',
                            required: ['message', 'two_factor_required', 'challenge_token', 'expires_in'],
                            properties: [
                                new OA\Property(
                                    property: 'message',
                                    type: 'string',
                                    example: 'أدخل رمز التحقق الثنائي لإكمال تسجيل الدخول.'
                                ),
                                new OA\Property(property: 'two_factor_required', type: 'boolean', example: true),
                                new OA\Property(property: 'challenge_token', type: 'string', example: 'kQ3x...'),
                                new OA\Property(property: 'expires_in', type: 'integer', example: 300),
                            ]
                        ),
                    ],
                    examples: [
                        new OA\Examples(
                            example: 'token',
                            summary: 'تسجيل دخول دون 2FA',
                            value: [
                                'message' => '.تم تسجيل الدخول بنجاح',
                                'token_type' => 'Bearer',
                                'access_token' => '1|abc...',
                                'data' => [
                                    'uuid' => '9b1c...',
                                    'first_name' => 'Ahmad',
                                    'last_name' => 'Ali',
                                    'display_name' => 'Ahmad Ali',
                                    'email' => 'user@example.com',
                                    'phone' => null,
                                ],
                            ]
                        ),
                        new OA\Examples(
                            example: 'two_factor',
                            summary: 'تسجيل دخول مع 2FA',
                            value: [
                                'message' => 'أدخل رمز التحقق الثنائي لإكمال تسجيل الدخول.',
                                'two_factor_required' => true,
                                'challenge_token' => 'kQ3x...',
                                'expires_in' => 300,
                            ]
                        ),
                    ]
                )
            ),

            new OA\Response(
                response: 401,
                description: 'بيانات الدخول غير صحيحة',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/Error',
                    example: ['message' => 'بيانات الدخول غير صحيحة.']
                )
            ),
            new OA\Response(
                response: 403,
                description: 'الحساب غير نشط',
                content: new OA\JsonContent(
                    ref: '#/components/schemas/Error',
                    example: ['message' => 'الحساب غير مفعل أو غير متاح لتسجيل الدخول.']
                )
            ),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    public function __invoke(LoginRequest $request)
    {
        $data = $request->validated();
        $identifier = $data['identifier'];
        $user = User::query()
            ->where(function ($query) use ($identifier) {
                $query->where('email', $identifier)
                    ->orWhere('phone', $identifier);
            })
            ->first();

        // R04-06: لا رد يكشف وجود الحساب أو قفله أو حالته قبل إثبات بيانات الاعتماد.
        // كلمة المرور تُفحص مرة واحدة دائمًا (بـ hash وهمي إن لم يوجد الحساب) لتقارب زمن الاستجابة.
        $passwordValid = Hash::check($data['password'], $user?->password ?: $this->dummyPasswordHash());
        // SEC-06: أحداث الدخول في auth_events (identifier_hash فقط — لا معرّف خام ولا كلمة مرور). لا تغيّر أي رد.
        $events = app(AuthEventRecorder::class);

        if (! $user) {
            $events->loginFailed(null, $identifier, AuthEventRecorder::REASON_UNKNOWN_IDENTIFIER, $request);

            return $this->invalidCredentials();
        }

        // مقفل: نفس رد البيانات الخاطئة أيًّا كانت كلمة المرور، دون عدّ ولا تمديد للقفل،
        // ودون توكن أو تحدّي 2FA — فلا يصبح الرد مؤشرًا على صحة كلمة المرور أثناء القفل.
        if ($user->locked_until?->isFuture()) {
            $events->loginFailed($user, $identifier, AuthEventRecorder::REASON_ACCOUNT_LOCKED, $request);

            return $this->invalidCredentials();
        }

        // انتهت مدة القفل: إعادة العداد إلى الصفر قبل فحص كلمة المرور.
        if ($user->locked_until !== null) {
            $user->forceFill([
                'failed_login_count' => 0,
                'locked_until' => null,
            ])->save();
        }

        if (! $passwordValid) {
            // نفس القاعدة (5 محاولات → 15 دقيقة)، لكن تحت قفل صف المستخدم حتى لا تضيع زيادة بطلب متزامن
            // ولا يُسجَّل حدث lockout مرتين لنفس القفل (SEC-06).
            [$user, $lockStarted] = DB::transaction(function () use ($user) {
                $fresh = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
                $wasLocked = (bool) $fresh->locked_until?->isFuture();

                $fresh->failed_login_count++;
                if ($fresh->failed_login_count >= 5 && ! $wasLocked) {
                    $fresh->locked_until = now()->addMinutes(15);
                }
                $fresh->save();

                return [$fresh, ! $wasLocked && (bool) $fresh->locked_until?->isFuture()];
            });

            $events->loginFailed($user, $identifier, AuthEventRecorder::REASON_INVALID_PASSWORD, $request);
            if ($lockStarted) {
                $events->lockout($user, 'password', $request);
            }

            return $this->invalidCredentials();
        }

        // R04-06: الحالة تُكشف لصاحب بيانات الاعتماد الصحيحة فقط.
        if ($user->status !== 'active') {
            $events->loginFailed($user, $identifier, AuthEventRecorder::REASON_ACCOUNT_INACTIVE, $request);

            return response()->json([
                'message' => 'الحساب غير مفعل أو غير متاح لتسجيل الدخول.',
            ], 403);
        }

        // K2: 2FA مفعّل → لا توكن بكلمة المرور وحدها؛ challenge_token يُكمَل عبر POST /auth/2fa/challenge.
        // عدّاد المحاولات الفاشلة لا يُصفَّر هنا: الرموز الخاطئة في التحدّي تُحسب ضمن قفل الحساب.
        // SEC-06: لا login_succeeded هنا — يُكتب بعد نجاح التحدّي فقط (TwoFactorChallengeService).
        if (app(TwoFactorService::class)->isEnabled($user)) {
            $challenges = app(TwoFactorChallengeService::class);

            return response()->json([
                'message' => 'أدخل رمز التحقق الثنائي لإكمال تسجيل الدخول.',
                'two_factor_required' => true,
                'challenge_token' => $challenges->issue($user, $request),
                'expires_in' => $challenges->ttlMinutes() * 60,
            ]);
        }

        $user->failed_login_count = 0;
        $user->locked_until = null;
        $user->last_login_at = now();
        $user->last_login_ip = $request->ip();
        $user->save();

        $sessions = app(SessionService::class);
        $isNewDevice = $sessions->isNewDevice($user, $request);

        $expiresAt = now()->addDays(
            (int) config('solaris.session_lifetime_days', 30),
        );

        $newToken = $user->createToken(
            'api',
            ['*'],
            $expiresAt,
        );

        $session = $sessions->start($user, $newToken, $request);
        $events->loginSucceeded($user, $session, 'password', $request);

        if ($isNewDevice) {
            $sessions->notifyNewLogin($user);
        }

        $token = $newToken->plainTextToken;

        return response()->json([
            'message' => '.تم تسجيل الدخول بنجاح',
            'token_type' => 'Bearer',
            'access_token' => $token,
            'data' => [
                'uuid' => $user->uuid,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'display_name' => $user->display_name,
                'email' => $user->email,
                'phone' => $user->phone,
            ],
        ]);
    }

    /** R04-06: الرد الموحّد لكل فشل قبل إثبات بيانات الاعتماد. */
    private function invalidCredentials(): JsonResponse
    {
        return response()->json([
            'message' => 'بيانات الدخول غير صحيحة.',
        ], 401);
    }

    /**
     * R04-06: hash لقيمة عشوائية بنفس خوارزمية وكلفة كلمات المرور الحالية، يُحسب مرة واحدة ويُخزَّن،
     * حتى يأخذ فحص حساب غير موجود زمنًا مقاربًا لفحص حساب موجود.
     */
    private function dummyPasswordHash(): string
    {
        $driver = (string) config('hashing.driver', 'bcrypt');
        $cost = (string) config("hashing.{$driver}.rounds", config("hashing.{$driver}.memory", ''));

        return Cache::rememberForever(
            "auth:login:dummy_password_hash:{$driver}:{$cost}",
            fn () => Hash::make(Str::random(40)),
        );
    }
}
