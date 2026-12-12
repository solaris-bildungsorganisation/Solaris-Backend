<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AccountType\ReviewAccountTypeRequest as DecideRequest;
use App\Http\Resources\AccountTypeRequestResource;
use App\Models\AccountTypeRequest;
use App\Policies\ScopeGuard;
use App\Services\Admin\AccountTypeRequestReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class AccountTypeRequestController extends Controller
{
    public function __construct(private readonly AccountTypeRequestReviewService $service) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', AccountTypeRequest::class);

        $filters = $request->validate([
            'status' => ['sometimes', 'string', Rule::in(['pending', 'under_review', 'approved', 'rejected', 'cancelled'])],
            'role' => ['sometimes', 'string', 'max:80'],
            'organization' => ['sometimes', 'integer', 'min:1'],
            'region' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $actor = $request->user();
        $query = ScopeGuard::visibleTo(
            AccountTypeRequest::query()->with(['user', 'requestedRole', 'organization', 'region', 'reviewer', 'grantedScope']),
            $actor,
            'account_type_requests.view_any',
        );

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (isset($filters['role'])) {
            $query->whereHas('requestedRole', fn ($q) => $q->where('name', $filters['role']));
        }
        if (isset($filters['organization'])) {
            $query->where('organization_id', $filters['organization']);
        }
        if (isset($filters['region'])) {
            $query->where('region_id', $filters['region']);
        }

        $page = $query->orderByDesc('created_at')
            ->paginate($filters['per_page'] ?? 15)
            ->withQueryString();

        return AccountTypeRequestResource::collection($page)->response();
    }

    public function show(AccountTypeRequest $request): AccountTypeRequestResource
    {
        Gate::authorize('view', $request);

        return AccountTypeRequestResource::make($request->load([
            'user', 'requestedRole', 'organization', 'region', 'reviewer', 'grantedScope',
        ]));
    }

    public function startReview(AccountTypeRequest $request): AccountTypeRequestResource
    {
        Gate::authorize('review', $request);

        $updated = $this->service->startReview($request, request()->user());

        return AccountTypeRequestResource::make($updated);
    }

    public function decide(DecideRequest $form, AccountTypeRequest $request): AccountTypeRequestResource
    {
        $values = $form->validated();
        $updated = $this->service->decide(
            $request,
            $values['decision'],
            $values['review_note'] ?? null,
            $form->user(),
        );

        return AccountTypeRequestResource::make($updated);
    }
}
