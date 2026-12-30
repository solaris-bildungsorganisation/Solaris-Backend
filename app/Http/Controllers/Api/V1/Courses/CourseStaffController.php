<?php

namespace App\Http\Controllers\Api\V1\Courses;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\User;
use App\Policies\ScopeGuard;
use App\Services\CourseStaffService;
use App\Services\Rbac\AccessResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

class CourseStaffController extends Controller
{
    public function __construct(
        private CourseStaffService $staffService,
        private AccessResolver $accessResolver
    ) {}

    #[OA\Get(
        path: '/v1/courses/{course}/staff',
        tags: ['Course Staff'],
        summary: 'عرض طاقم العمل المعيّن في الدورة',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'course',
                in: 'path',
                required: true,
                description: 'معرّف الدورة (ID أو UUID حسب ربط المسار)',
                schema: new OA\Schema(type: 'string', example: '9b1c...')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'نجاح. يُعيد قائمة أعضاء الطاقم المعيّنين للدورة.',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'array',
                            items: new OA\Items(type: 'object'),
                            example: [
                                [
                                    'uuid' => '9b1c...',
                                    'name' => 'Ahmad Ali',
                                    'email' => 'instructor@example.com',
                                    'role' => 'instructor',
                                ],
                            ]
                        ),
                    ]
                ),
            ),
            new OA\Response(response: 401, description: 'غير مصادق (التوكن مفقود أو غير صالح)'),
            new OA\Response(response: 403, description: 'غير مصرح — يتطلب صلاحية courses.view وأن يكون المستخدم ضمن نطاق الدورة (ScopeGuard)'),
            new OA\Response(response: 404, description: 'الدورة غير موجودة'),
        ]
    )]
    public function index(Request $request, Course $course): JsonResponse
    {
        $actor = $request->user();

        abort_unless(
            $this->accessResolver->for($actor)->has('courses.view')
            && ScopeGuard::covers($actor, $course, 'courses.view'),
            403
        );

        return response()->json([
            'data' => $this->staffService->list($course),
        ]);
    }

    #[OA\Post(
        path: '/v1/courses/{course}/staff',
        tags: ['Course Staff'],
        summary: 'تعيين عضو جديد في طاقم الدورة',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'course',
                in: 'path',
                required: true,
                description: 'معرّف الدورة (ID أو UUID حسب ربط المسار)',
                schema: new OA\Schema(type: 'string', example: '9b1c...')
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: [
                new OA\MediaType(
                    mediaType: 'application/json',
                    schema: new OA\Schema(
                        type: 'object',
                        required: ['user_id', 'role'],
                        properties: [
                            new OA\Property(
                                property: 'user_id',
                                type: 'string',
                                format: 'uuid',
                                description: 'UUID الخاص بالمستخدم المراد تعيينه (يجب أن يكون موجوداً في جدول users)',
                                example: '9b1c2d3e-4f5a-6b7c-8d9e-0f1a2b3c4d5e'
                            ),
                            new OA\Property(
                                property: 'role',
                                type: 'string',
                                enum: ['instructor', 'trainer', 'manager'],
                                description: 'الدور الوظيفي داخل الدورة',
                                example: 'instructor'
                            ),
                        ]
                    )
                ),
            ]
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'تم تعيين عضو الطاقم للدورة بنجاح.',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'message',
                            type: 'string',
                            example: 'Course staff member assigned successfully.'
                        ),
                    ]
                ),
            ),
            new OA\Response(response: 401, description: 'غير مصادق (التوكن مفقود أو غير صالح)'),
            new OA\Response(response: 403, description: 'غير مصرح — يتطلب صلاحية courses.manage_staff وأن يغطي نطاق المستخدم (ScopeGuard) كلاً من الدورة والمستخدم المستهدف'),
            new OA\Response(response: 404, description: 'الدورة أو المستخدم غير موجود'),
            new OA\Response(response: 422, description: 'فشل التحقق من المدخلات (user_id غير صالح أو غير موجود، أو role خارج القيم المسموحة)'),
        ]
    )]
    public function store(Request $request, Course $course): JsonResponse
    {
        $actor = $request->user();

        abort_unless(
            $this->accessResolver->for($actor)->has('courses.manage_staff')
            && ScopeGuard::covers($actor, $course, 'courses.manage_staff'),
            403
        );

        $validated = $request->validate([
            'user_id' => ['required', 'uuid', 'exists:users,uuid'],
            'role' => ['required', Rule::in(['instructor', 'trainer', 'manager'])],
        ]);

        $user = User::where('uuid', $validated['user_id'])->firstOrFail();

        abort_unless(
            ScopeGuard::covers($actor, $user, 'courses.manage_staff'),
            403
        );

        $this->staffService->assign(
            $course,
            $user,
            $validated['role'],
            $actor
        );

        return response()->json([
            'message' => 'Course staff member assigned successfully.',
        ], 201);
    }

    #[OA\Delete(
        path: '/v1/courses/{course}/staff/{user}',
        tags: ['Course Staff'],
        summary: 'إزالة عضو من طاقم الدورة',
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'course',
                in: 'path',
                required: true,
                description: 'معرّف الدورة (ID أو UUID حسب ربط المسار)',
                schema: new OA\Schema(type: 'string', example: '9b1c...')
            ),
            new OA\Parameter(
                name: 'user',
                in: 'path',
                required: true,
                description: 'معرّف المستخدم المراد إزالته من طاقم الدورة (ID أو UUID حسب ربط المسار)',
                schema: new OA\Schema(type: 'string', example: '9b1c2d3e-4f5a-6b7c-8d9e-0f1a2b3c4d5e')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'تمت إزالة عضو الطاقم من الدورة بنجاح.',
                content: new OA\JsonContent(
                    properties: [
                        new OA\Property(
                            property: 'message',
                            type: 'string',
                            example: 'Course staff member removed successfully.'
                        ),
                    ]
                ),
            ),
            new OA\Response(response: 401, description: 'غير مصادق (التوكن مفقود أو غير صالح)'),
            new OA\Response(response: 403, description: 'غير مصرح — يتطلب صلاحية courses.manage_staff وأن يغطي نطاق المستخدم (ScopeGuard) كلاً من الدورة والمستخدم المستهدف'),
            new OA\Response(response: 404, description: 'الدورة أو المستخدم غير موجود'),
        ]
    )]
    public function destroy(
        Request $request,
        Course $course,
        User $user
    ): JsonResponse {
        $actor = $request->user();

        abort_unless(
            $this->accessResolver->for($actor)->has('courses.manage_staff')
            && ScopeGuard::covers($actor, $course, 'courses.manage_staff'),
            403
        );

        abort_unless(
            ScopeGuard::covers($actor, $user, 'courses.manage_staff'),
            403
        );

        $this->staffService->remove($course, $user, $actor);

        return response()->json([
            'message' => 'Course staff member removed successfully.',
        ]);
    }
}
