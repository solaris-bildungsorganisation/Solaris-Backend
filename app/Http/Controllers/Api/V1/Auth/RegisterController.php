<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use OpenApi\Attributes as OA;

class RegisterController extends Controller
{
    #[OA\Post(
        path: '/v1/auth/register',
        summary: 'إنشاء حساب جديد',
        tags: ['Auth'],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['first_name', 'last_name', 'password', 'password_confirmation'],
                properties: [
                    new OA\Property(
                        property: 'first_name',
                        type: 'string',
                        example: 'أحمد'
                    ),
                    new OA\Property(
                        property: 'last_name',
                        type: 'string',
                        example: 'محمد'
                    ),
                    new OA\Property(
                        property: 'display_name',
                        type: 'string',
                        nullable: true,
                        example: 'Ahmed M'
                    ),
                    new OA\Property(
                        property: 'email',
                        type: 'string',
                        format: 'email',
                        nullable: true,
                        description: 'أرسل البريد أو الهاتف؛ يجب توفير أحدهما',
                        example: 'user@example.com'
                    ),
                    new OA\Property(
                        property: 'phone',
                        type: 'string',
                        nullable: true,
                        description: 'أرسل الهاتف أو البريد؛ يجب توفير أحدهما',
                        example: '+963912345678'
                    ),
                    new OA\Property(
                        property: 'account_type',
                        type: 'string',
                        nullable: true,
                        description: 'اختياري؛ إذا لم يُرسل يُستخدم academic_student',
                        example: 'academic_student'
                    ),
                    new OA\Property(
                        property: 'password',
                        type: 'string',
                        format: 'password',
                        example: 'StrongPassword123!'
                    ),
                    new OA\Property(
                        property: 'password_confirmation',
                        type: 'string',
                        format: 'password',
                        example: 'StrongPassword123!'
                    ),
                ],
                examples: [
                    'arabic' => new OA\Examples(
                        example: 'arabic',
                        summary: 'طلب التسجيل (عربي)',
                        value: [
                            'first_name' => 'أحمد',
                            'last_name' => 'محمد',
                            'email' => 'user@example.com',
                            'password' => 'StrongPassword123!',
                            'password_confirmation' => 'StrongPassword123!',
                        ]
                    ),
                    'english' => new OA\Examples(
                        example: 'english',
                        summary: 'Registration request (English)',
                        value: [
                            'first_name' => 'Ahmed',
                            'last_name' => 'Mohamed',
                            'email' => 'user@example.com',
                            'password' => 'StrongPassword123!',
                            'password_confirmation' => 'StrongPassword123!',
                        ]
                    ),
                ]
            )
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'تم إنشاء الحساب بنجاح',
                content: new OA\JsonContent(
                    required: ['message', 'data'],
                    properties: [
                        new OA\Property(property: 'message', type: 'string', example: 'تم إنشاء الحساب وإرسال نوع الحساب للمراجعة.'),
                        new OA\Property(property: 'data', type: 'object', properties: [
                            new OA\Property(property: 'uuid', type: 'string', example: '9b1c...'),
                            new OA\Property(property: 'first_name', type: 'string', example: 'أحمد'),
                            new OA\Property(property: 'last_name', type: 'string', example: 'محمد'),
                            new OA\Property(property: 'display_name', type: 'string', nullable: true, example: 'Ahmed M'),
                            new OA\Property(property: 'email', type: 'string', nullable: true, example: 'user@example.com'),
                            new OA\Property(property: 'phone', type: 'string', nullable: true, example: null),
                            new OA\Property(property: 'account_status', type: 'string', example: 'pending_verification'),
                            new OA\Property(property: 'account_type', type: 'string', example: 'academic_student'),
                            new OA\Property(property: 'account_type_status', type: 'string', example: 'under_review'),
                        ]),
                    ],
                    example: [
                        'message' => 'تم إنشاء الحساب وإرسال نوع الحساب للمراجعة.',
                        'data' => [
                            'uuid' => '9b1c-3d4e-...',
                            'first_name' => 'أحمد',
                            'last_name' => 'محمد',
                            'display_name' => null,
                            'email' => 'user@example.com',
                            'phone' => null,
                            'account_status' => 'pending_verification',
                            'account_type' => 'academic_student',
                            'account_type_status' => 'under_review',
                        ],
                    ]
                )
            ),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
            new OA\Response(response: 429, ref: '#/components/responses/TooManyRequests'),
        ]
    )]
    /**
     * Handle the incoming request.
     */
    public function __invoke(RegisterRequest $request)
    {
        $data = $request->validated();

        // إذا لم يرسل المستخدم نوع الحساب، يكون طالبًا أكاديميًا.
        $roleKey = $data['account_type'] ?? 'academic_student';

        $role = Role::query()
            ->where('name', $roleKey)
            ->where('is_active', true)
            ->where('is_self_registrable', true)
            ->first();

        if (! $role) {
            return response()->json([
                'message' => 'نوع الحساب غير متاح للتسجيل.',
            ], 422);
        }

        $user = DB::transaction(function () use ($data, $role) {
            $user = User::create([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'display_name' => $data['display_name'] ?? null,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'password' => $data['password'],
            ]);

            $typeRequest = $user->accountTypeRequests()->create([
                'requested_role_id' => $role->id,
                'purpose' => 'طلب نوع حساب عند التسجيل',
            ]);

            $typeRequest->status = 'under_review';
            $typeRequest->save();

            return $user;
        });

        return response()->json([
            'message' => 'تم إنشاء الحساب وإرسال نوع الحساب للمراجعة.',
            'data' => [
                'uuid' => $user->uuid,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'display_name' => $user->display_name,
                'email' => $user->email,
                'phone' => $user->phone,
                'account_status' => $user->status,
                'account_type' => $role->name,
                'account_type_status' => 'under_review',
            ],
        ], 201);
    }
}
