<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\TwoFactorChallengeRequest;
use App\Services\Auth\TwoFactorChallengeService;
use Illuminate\Http\JsonResponse;
use OpenApi\Attributes as OA;

/**
 * K2 — إكمال الدخول بتحدّي 2FA (FR-AUTH-009, 025, 028 · NFR-SEC MFA · D8).
 * مسار عام (بلا توكن) + throttle. المنطق كله في TwoFactorChallengeService.
 */
class TwoFactorChallengeController extends Controller
{
    #[OA\Post(
        path: '/v1/auth/2fa/challenge',
        tags: ['Two-Factor Auth'],
        summary: 'إكمال الدخول: challenge_token + رمز التطبيق أو رمز استرداد → التوكن والجلسة',
        description: 'challenge_token يأتي من POST /v1/auth/login عندما تكون الاستجابة two_factor_required = true. '
            .'صالح 5 دقائق، يُستخدم مرة واحدة، ويبطل بعد 5 رموز خاطئة. الرموز الخاطئة تُحسب ضمن قفل الحساب (5 محاولات → 15 دقيقة). '
            .'الجلسة الجديدة تُعدّ متحقَّقًا منها (step-up) لمدة 15 دقيقة. محدود بـ 5 طلبات في الدقيقة.',
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['challenge_token'],
                properties: [
                    new OA\Property(property: 'challenge_token', type: 'string', example: 'kQ3x...'),
                    new OA\Property(property: 'code', type: 'string', description: 'رمز التطبيق (6 أرقام)', example: '123456'),
                    new OA\Property(property: 'recovery_code', type: 'string', description: 'رمز استرداد', example: 'a1b2c-3d4e5'),
                    new OA\Property(property: 'device_name', type: 'string', nullable: true, example: 'Chrome on Windows'),
                    new OA\Property(property: 'platform', type: 'string', nullable: true, example: 'web'),
                ],
                examples: [
                    'arabic' => new OA\Examples(example: 'arabic', summary: 'تحدي المصادقة الثنائية (عربي)', value: ['challenge_token' => 'kQ3x...', 'code' => '123456']),
                    'english' => new OA\Examples(example: 'english', summary: '2FA challenge request (English)', value: ['challenge_token' => 'kQ3x...', 'code' => '123456']),
                ]
            )
        ),

        responses: [
            new OA\Response(
                response: 200,
                description: 'تم تسجيل الدخول وإصدار التوكن والجلسة بعد نجاح المصادقة الثنائية.',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['message', 'token_type', 'access_token', 'data', 'two_factor'],
                    properties: [
                        new OA\Property(property: 'message', type: 'string', example: '.تم تسجيل الدخول بنجاح'),
                        new OA\Property(property: 'token_type', type: 'string', example: 'Bearer'),
                        new OA\Property(property: 'access_token', type: 'string', example: '12|xyz...'),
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
                        new OA\Property(
                            property: 'two_factor',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'method', type: 'string', example: 'totp'),
                                new OA\Property(property: 'recovery_codes_remaining', type: 'integer', example: 8),
                            ]
                        ),
                    ],
                    example: [
                        'message' => '.تم تسجيل الدخول بنجاح',
                        'token_type' => 'Bearer',
                        'access_token' => '12|xyz...',
                        'data' => [
                            'uuid' => '9b1c...',
                            'first_name' => 'Ahmad',
                            'last_name' => 'Ali',
                            'display_name' => 'Ahmad Ali',
                            'email' => 'user@example.com',
                            'phone' => null,
                        ],
                        'two_factor' => [
                            'method' => 'totp',
                            'recovery_codes_remaining' => 8,
                        ],
                    ]
                ),
            ),
            new OA\Response(
                response: 401,
                description: 'رمز التحقق غير صحيح أو التحدي غير صالح أو مستخدم مسبقًا.',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['message', 'code'],
                    properties: [
                        new OA\Property(property: 'message', type: 'string', example: 'رمز التحقق غير صحيح أو مستخدم مسبقًا.'),
                        new OA\Property(property: 'code', type: 'string', enum: ['invalid_code', 'challenge_invalid']),
                    ],
                    examples: [
                        new OA\Examples(
                            example: 'invalid_code',
                            summary: 'رمز تحقق غير صحيح',
                            value: [
                                'message' => 'رمز التحقق غير صحيح أو مستخدم مسبقًا.',
                                'code' => 'invalid_code',
                            ]
                        ),
                        new OA\Examples(
                            example: 'challenge_invalid',
                            summary: 'تحدٍ غير صالح',
                            value: [
                                'message' => 'رمز التحقق غير صحيح أو مستخدم مسبقًا.',
                                'code' => 'challenge_invalid',
                            ]
                        ),
                    ]
                ),
            ),
            new OA\Response(
                response: 403,
                description: 'الحساب غير نشط أو غير متاح.',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['message', 'code'],
                    properties: [
                        new OA\Property(property: 'message', type: 'string', example: 'الحساب غير نشط أو غير متاح.'),
                        new OA\Property(property: 'code', type: 'string', example: 'account_unavailable'),
                    ],
                    example: [
                        'message' => 'الحساب غير نشط أو غير متاح.',
                        'code' => 'account_unavailable',
                    ]
                ),
            ),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(
                response: 423,
                description: 'الحساب مقفل مؤقتًا.',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['message', 'code'],
                    properties: [
                        new OA\Property(property: 'message', type: 'string', example: 'الحساب مقفل مؤقتًا بسبب كثرة المحاولات الفاشلة.'),
                        new OA\Property(property: 'code', type: 'string', example: 'account_locked'),
                    ],
                    example: [
                        'message' => 'الحساب مقفل مؤقتًا بسبب كثرة المحاولات الفاشلة.',
                        'code' => 'account_locked',
                    ]
                ),
            ),
            new OA\Response(
                response: 409,
                description: 'التحدي قيد المعالجة حاليًا.',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['message', 'code'],
                    properties: [
                        new OA\Property(property: 'message', type: 'string', example: 'هذا التحدي قيد المعالجة حالياً.'),
                        new OA\Property(property: 'code', type: 'string', example: 'challenge_in_progress'),
                    ],
                    example: [
                        'message' => 'هذا التحدي قيد المعالجة حالياً.',
                        'code' => 'challenge_in_progress',
                    ]
                ),
            ),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ],

    )]
    public function __invoke(TwoFactorChallengeRequest $request, TwoFactorChallengeService $challenges): JsonResponse
    {
        $result = $challenges->complete(
            $request->validated('challenge_token'),
            $request->validated('code'),
            $request->validated('recovery_code'),
            $request,
        );

        $user = $result['user'];

        return response()->json([
            'message' => '.تم تسجيل الدخول بنجاح',
            'token_type' => 'Bearer',
            'access_token' => $result['token'],
            'data' => [
                'uuid' => $user->uuid,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'display_name' => $user->display_name,
                'email' => $user->email,
                'phone' => $user->phone,
            ],
            'two_factor' => [
                'method' => $result['method'],
                'recovery_codes_remaining' => count($user->two_factor_recovery_codes ?? []),
            ],
        ]);
    }
}
