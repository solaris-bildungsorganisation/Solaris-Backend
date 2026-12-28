<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Content\StoreSuccessStoryRequest;
use App\Http\Requests\Admin\Content\UpdateSuccessStoryRequest;
use App\Http\Resources\AdminSuccessStoryResource;
use App\Models\SuccessStory;
use App\Models\User;
use App\Policies\ScopeGuard;
use App\Services\Admin\SuccessStoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Gate;
use OpenApi\Attributes as OA;

#[OA\Schema(
    schema: 'ApiError',
    type: 'object',
    required: ['message'],
    properties: [
        new OA\Property(
            property: 'message',
            type: 'string',
            example: 'The given data was invalid.',
        ),
        new OA\Property(
            property: 'errors',
            type: 'object',
            nullable: true,
            additionalProperties: true,
            example: ['title.en' => ['The title.en field is required.']],
        ),
    ],
)]
#[OA\Schema(
    schema: 'CreateSuccessStoryRequest',
    type: 'object',
    required: ['title', 'body'],
    properties: [
        new OA\Property(
            property: 'title',
            type: 'object',
            required: ['ar', 'en', 'de'],
            properties: [
                new OA\Property(property: 'ar', type: 'string', maxLength: 255),
                new OA\Property(property: 'en', type: 'string', maxLength: 255),
                new OA\Property(property: 'de', type: 'string', maxLength: 255),
            ],
        ),
        new OA\Property(
            property: 'summary',
            type: 'object',
            nullable: true,
            properties: [
                new OA\Property(property: 'ar', type: 'string', nullable: true, maxLength: 2000),
                new OA\Property(property: 'en', type: 'string', nullable: true, maxLength: 2000),
                new OA\Property(property: 'de', type: 'string', nullable: true, maxLength: 2000),
            ],
        ),
        new OA\Property(
            property: 'body',
            type: 'object',
            required: ['ar', 'en', 'de'],
            properties: [
                new OA\Property(property: 'ar', type: 'string', minLength: 20),
                new OA\Property(property: 'en', type: 'string', minLength: 20),
                new OA\Property(property: 'de', type: 'string', minLength: 20),
            ],
        ),
        new OA\Property(property: 'subject_user_id', type: 'integer', nullable: true),
        new OA\Property(property: 'organization_id', type: 'integer', nullable: true),
        new OA\Property(property: 'country_id', type: 'integer', nullable: true),
        new OA\Property(property: 'region_id', type: 'integer', nullable: true),
    ],
    example: [
        'title' => [
            'ar' => 'قصة نجاح',
            'en' => 'A success story',
            'de' => 'Eine Erfolgsgeschichte',
        ],
        'summary' => [
            'ar' => 'ملخص تجريبي',
            'en' => 'Test summary',
            'de' => 'Testzusammenfassung',
        ],
        'body' => [
            'ar' => 'هذه قصة نجاح تجريبية طويلة بما يكفي لاجتياز حد التحقق المقرر.',
            'en' => 'A sufficiently long success story body for the OpenAPI example.',
            'de' => 'Dies ist ein ausreichend langer Text für die Beispielgeschichte.',
        ],
        'subject_user_id' => null,
        'organization_id' => null,
        'country_id' => null,
        'region_id' => null,
    ],
)]
#[OA\Schema(
    schema: 'UpdateSuccessStoryRequest',
    type: 'object',
    properties: [
        new OA\Property(
            property: 'title',
            type: 'object',
            required: ['ar', 'en', 'de'],
            properties: [
                new OA\Property(property: 'ar', type: 'string', maxLength: 255),
                new OA\Property(property: 'en', type: 'string', maxLength: 255),
                new OA\Property(property: 'de', type: 'string', maxLength: 255),
            ],
        ),
        new OA\Property(
            property: 'summary',
            type: 'object',
            nullable: true,
            properties: [
                new OA\Property(property: 'ar', type: 'string', nullable: true, maxLength: 2000),
                new OA\Property(property: 'en', type: 'string', nullable: true, maxLength: 2000),
                new OA\Property(property: 'de', type: 'string', nullable: true, maxLength: 2000),
            ],
        ),
        new OA\Property(
            property: 'body',
            type: 'object',
            required: ['ar', 'en', 'de'],
            properties: [
                new OA\Property(property: 'ar', type: 'string', minLength: 20),
                new OA\Property(property: 'en', type: 'string', minLength: 20),
                new OA\Property(property: 'de', type: 'string', minLength: 20),
            ],
        ),
        new OA\Property(property: 'subject_user_id', type: 'integer', nullable: true),
        new OA\Property(property: 'organization_id', type: 'integer', nullable: true),
        new OA\Property(property: 'country_id', type: 'integer', nullable: true),
        new OA\Property(property: 'region_id', type: 'integer', nullable: true),
    ],
    example: [
        'title' => [
            'ar' => 'عنوان محدّث',
            'en' => 'Updated title',
            'de' => 'Aktualisierter Titel',
        ],
    ],
)]
class SuccessStoryController extends Controller
{
    public function __construct(
        private readonly SuccessStoryService $service,
    ) {}

    #[OA\Get(
        path: '/v1/admin/success-stories',
        summary: 'List success stories within the authorized scope',
        tags: ['Admin - Success Stories'],
        security: [['bearerAuth' => []]],
        responses: [
            new OA\Response(response: 200, description: 'Success story list'),
            new OA\Response(
                response: 401,
                description: 'Unauthenticated',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'Permission denied',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', SuccessStory::class);

        /** @var User $actor */
        $actor = $request->user();
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        $query = ScopeGuard::visibleTo(
            SuccessStory::query(),
            $actor,
            'success_stories.manage',
        );

        return AdminSuccessStoryResource::collection(
            $query->orderByDesc('created_at')->paginate($perPage),
        );
    }

    #[OA\Post(
        path: '/v1/admin/success-stories',
        summary: 'Create a success story draft',
        tags: ['Admin - Success Stories'],
        security: [['bearerAuth' => []]],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/CreateSuccessStoryRequest'),
        ),
        responses: [
            new OA\Response(response: 201, description: 'Draft created'),
            new OA\Response(
                response: 401,
                description: 'Unauthenticated',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'Permission or scope denied',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid input',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function store(StoreSuccessStoryRequest $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $story = $this->service->create($request->validated(), $actor);

        return AdminSuccessStoryResource::make($story)
            ->response()
            ->setStatusCode(201);
    }

    #[OA\Get(
        path: '/v1/admin/success-stories/{story}',
        summary: 'Show an administrative success story',
        tags: ['Admin - Success Stories'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'story',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Success story data'),
            new OA\Response(
                response: 401,
                description: 'Unauthenticated',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'Permission denied',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 404,
                description: 'Story not found or outside scope',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function show(SuccessStory $story): AdminSuccessStoryResource
    {
        Gate::authorize('view', $story);

        return AdminSuccessStoryResource::make($story);
    }

    #[OA\Put(
        path: '/v1/admin/success-stories/{story}',
        summary: 'Replace editable success story fields',
        tags: ['Admin - Success Stories'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'story',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateSuccessStoryRequest'),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Story updated'),
            new OA\Response(
                response: 401,
                description: 'Unauthenticated',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'Permission denied',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 404,
                description: 'Story not found or outside scope',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid input or protected fields',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    #[OA\Patch(
        path: '/v1/admin/success-stories/{story}',
        summary: 'Partially update editable success story fields',
        tags: ['Admin - Success Stories'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'story',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(ref: '#/components/schemas/UpdateSuccessStoryRequest'),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Story updated'),
            new OA\Response(
                response: 401,
                description: 'Unauthenticated',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'Permission denied',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 404,
                description: 'Story not found or outside scope',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 422,
                description: 'Invalid input or protected fields',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function update(
        UpdateSuccessStoryRequest $request,
        SuccessStory $story,
    ): AdminSuccessStoryResource {
        /** @var User $actor */
        $actor = $request->user();
        $updated = $this->service->update($story, $request->validated(), $actor);

        return AdminSuccessStoryResource::make($updated);
    }

    #[OA\Delete(
        path: '/v1/admin/success-stories/{story}',
        summary: 'Soft-delete a success story',
        tags: ['Admin - Success Stories'],
        security: [['bearerAuth' => []]],
        parameters: [
            new OA\Parameter(
                name: 'story',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(response: 204, description: 'Story soft-deleted'),
            new OA\Response(
                response: 401,
                description: 'Unauthenticated',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 403,
                description: 'Permission denied',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
            new OA\Response(
                response: 404,
                description: 'Story not found or outside scope',
                content: new OA\JsonContent(ref: '#/components/schemas/ApiError'),
            ),
        ],
    )]
    public function destroy(Request $request, SuccessStory $story): HttpResponse
    {
        Gate::authorize('delete', $story);

        /** @var User $actor */
        $actor = $request->user();
        $this->service->delete($story, $actor);

        return response()->noContent();
    }
}
