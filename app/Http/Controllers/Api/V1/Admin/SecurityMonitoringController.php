<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Security\ListLockedAccountsRequest;
use App\Http\Requests\Admin\Security\ListSecurityEventsRequest;
use App\Http\Requests\Admin\Security\UnlockUserRequest;
use App\Http\Resources\Security\AuthEventResource;
use App\Http\Resources\Security\LockedAccountResource;
use App\Models\AuthEvent;
use App\Models\User;
use App\Services\Admin\SecurityMonitoringService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

/**
 * SEC-06 — مراقبة الأمان وفك قفل الحسابات.
 *
 *  - GET  /admin/security/events           auth_events.view (S)
 *  - GET  /admin/security/summary          auth_events.view (S)
 *  - GET  /admin/security/locked-accounts  auth_events.view (S)
 *  - POST /admin/users/{user}/unlock       users.update_status (S, MFA)
 */
class SecurityMonitoringController extends Controller
{
    public function __construct(private readonly SecurityMonitoringService $service) {}

    #[OA\Get(
        path: '/v1/admin/security/events',
        operationId: 'adminSecurityEventsIndex',
        summary: 'سجل أحداث المصادقة',
        description: 'أحداث auth_events ضمن نطاق المسؤول (auth_events.view). الأحداث التي لا ترتبط بمستخدم (معرّف غير موجود) تظهر للنطاق العام فقط. لا تُعرض بيانات دخول خام؛ identifier_hash هو HMAC-SHA256.',
        security: [['bearerAuth' => []]],
        tags: ['Admin - Security Monitoring'],
        parameters: [
            new OA\Parameter(name: 'event', in: 'query', required: false, description: 'نوع الحدث', schema: new OA\Schema(type: 'string', enum: SecurityMonitoringService::KNOWN_EVENTS)),
            new OA\Parameter(name: 'user', in: 'query', required: false, description: 'UUID المستخدم', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'ip', in: 'query', required: false, description: 'عنوان IP', schema: new OA\Schema(type: 'string', example: '203.0.113.10')),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'من تاريخ/وقت', schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'إلى تاريخ/وقت (≥ from)', schema: new OA\Schema(type: 'string', format: 'date-time')),
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 25, minimum: 1, maximum: 100)),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'صفحة من الأحداث', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'array', items: new OA\Items(properties: [
                    new OA\Property(property: 'event', type: 'string', example: 'login_failed'),
                    new OA\Property(property: 'user', type: 'object', nullable: true, properties: [
                        new OA\Property(property: 'uuid', type: 'string', format: 'uuid'),
                        new OA\Property(property: 'display_name', type: 'string'),
                    ]),
                    new OA\Property(property: 'identifier_hash', type: 'string', nullable: true, example: '9f2c…'),
                    new OA\Property(property: 'ip_address', type: 'string', nullable: true),
                    new OA\Property(property: 'user_agent', type: 'string', nullable: true),
                    new OA\Property(property: 'metadata', type: 'object', example: ['reason' => 'invalid_password']),
                    new OA\Property(property: 'created_at', type: 'string', format: 'date-time'),
                ], type: 'object')),
                new OA\Property(property: 'links', type: 'object'),
                new OA\Property(property: 'meta', type: 'object'),
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا توجد صلاحية auth_events.view'),
            new OA\Response(response: 422, description: 'فلاتر غير صحيحة'),
        ]
    )]
    public function events(ListSecurityEventsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', AuthEvent::class);

        return AuthEventResource::collection(
            $this->service->events($request->user(), $request->validated())
        );
    }

    #[OA\Get(
        path: '/v1/admin/security/summary',
        operationId: 'adminSecuritySummary',
        summary: 'ملخص أمني لآخر 24 ساعة',
        description: 'محاولات فاشلة، حالات قفل، فك قفل، دخول ناجح، الحسابات المقفلة الآن، وأكثر 10 عناوين IP فشلًا — ضمن نطاق المسؤول. مخزّن مؤقتًا 60 ثانية بمفتاح مستقل لكل مجموعة نطاقات.',
        security: [['bearerAuth' => []]],
        tags: ['Admin - Security Monitoring'],
        responses: [
            new OA\Response(response: 200, description: 'الملخص', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'object', properties: [
                    new OA\Property(property: 'window_hours', type: 'integer', example: 24),
                    new OA\Property(property: 'cards', type: 'array', items: new OA\Items(properties: [
                        new OA\Property(property: 'key', type: 'string', enum: ['failed_attempts', 'failed_password_attempts', 'failed_two_factor_attempts', 'lockouts', 'unlocks', 'successful_logins', 'locked_accounts_now']),
                        new OA\Property(property: 'value', type: 'integer', example: 3),
                    ], type: 'object')),
                    new OA\Property(property: 'top_failed_ips', type: 'array', items: new OA\Items(properties: [
                        new OA\Property(property: 'ip_address', type: 'string', example: '203.0.113.10'),
                        new OA\Property(property: 'failures', type: 'integer', example: 7),
                    ], type: 'object')),
                    new OA\Property(property: 'generated_at', type: 'string', format: 'date-time'),
                ]),
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا توجد صلاحية auth_events.view'),
        ]
    )]
    public function summary(): JsonResponse
    {
        Gate::authorize('viewSummary', AuthEvent::class);

        return response()->json(['data' => $this->service->summary(request()->user())]);
    }

    #[OA\Get(
        path: '/v1/admin/security/locked-accounts',
        operationId: 'adminSecurityLockedAccounts',
        summary: 'الحسابات المقفلة حاليًا',
        description: 'المستخدمون ضمن نطاق المسؤول الذين locked_until لديهم في المستقبل.',
        security: [['bearerAuth' => []]],
        tags: ['Admin - Security Monitoring'],
        parameters: [
            new OA\Parameter(name: 'per_page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 25, minimum: 1, maximum: 100)),
            new OA\Parameter(name: 'page', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: 1, minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'صفحة من الحسابات المقفلة', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', type: 'array', items: new OA\Items(ref: '#/components/schemas/LockedAccount')),
                new OA\Property(property: 'links', type: 'object'),
                new OA\Property(property: 'meta', type: 'object'),
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا توجد صلاحية auth_events.view'),
        ]
    )]
    public function lockedAccounts(ListLockedAccountsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewLockedAccounts', AuthEvent::class);

        return LockedAccountResource::collection(
            $this->service->lockedAccounts($request->user(), (int) $request->validated('per_page', 25))
        );
    }

    #[OA\Post(
        path: '/v1/admin/users/{user}/unlock',
        operationId: 'adminUsersUnlock',
        summary: 'فك قفل حساب',
        description: 'يصفّر locked_until و failed_login_count. يتطلب users.update_status ضمن النطاق، وتحققًا إضافيًا MFA (step-up)، ولا يُسمح على الحساب نفسه ولا على رتبة مساوية أو أعلى. السبب إلزامي ويُحفظ في activity_log، ويُسجَّل حدث unlocked في auth_events.',
        security: [['bearerAuth' => []]],
        tags: ['Admin - Security Monitoring'],
        parameters: [
            new OA\Parameter(name: 'user', in: 'path', required: true, description: 'UUID المستخدم', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            required: ['reason'],
            properties: [new OA\Property(property: 'reason', type: 'string', minLength: 3, maxLength: 500, example: 'تم التحقق من هوية المستخدم عبر الدعم الفني')]
        )),
        responses: [
            new OA\Response(response: 200, description: 'تم فك القفل', content: new OA\JsonContent(properties: [
                new OA\Property(property: 'data', ref: '#/components/schemas/LockedAccount'),
            ])),
            new OA\Response(response: 401, description: 'غير مصادق'),
            new OA\Response(response: 403, description: 'لا صلاحية، أو الحساب نفسه، أو رتبة مساوية/أعلى، أو MFA غير مؤكد'),
            new OA\Response(response: 404, description: 'المستخدم غير موجود أو خارج النطاق'),
            new OA\Response(response: 409, description: 'الحساب غير مقفل'),
            new OA\Response(response: 422, description: 'السبب مفقود أو غير صالح'),
        ]
    )]
    public function unlock(UnlockUserRequest $request, User $user): LockedAccountResource
    {
        Gate::authorize('unlock', $user);

        return new LockedAccountResource(
            $this->service->unlock($user, $request->user(), $request->validated('reason'), $request)
        );
    }
}
