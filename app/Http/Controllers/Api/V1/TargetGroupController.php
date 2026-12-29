<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTargetGroupRequest;
use App\Http\Requests\UpdateTargetGroupRequest;
use App\Http\Resources\TargetGroupResource;
use App\Models\TargetGroup;
use App\Services\CourseTaxonomyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TargetGroupController extends Controller
{
    public function __construct(private CourseTaxonomyService $service) {}

    public function publicIndex(Request $request): JsonResponse
    {
        $locale = $request->header('Accept-Language', 'ar');
        return response()->json([
            'data' => $this->service->activeTargetGroups($locale),
        ]);
    }


    public function store(StoreTargetGroupRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['slug'] = $this->generateSlug($data['name'], $data['slug'] ?? null);
        $data['is_active'] = $data['is_active'] ?? true;

        $group = TargetGroup::create($data);
        $this->service->flushCache();

        return (new TargetGroupResource($group))->response()->setStatusCode(201);
    }


    public function update(UpdateTargetGroupRequest $request, TargetGroup $targetGroup): JsonResponse
    {
        $data = $request->validated();

        if (isset($data['name']) && !isset($data['slug'])) {
            $data['slug'] = $this->generateSlug($data['name'], null, $targetGroup->id);
        }

        $targetGroup->update($data);
        $this->service->flushCache();

        return (new TargetGroupResource($targetGroup))->response();
    }


    public function destroy(TargetGroup $targetGroup): JsonResponse
    {
        $targetGroup->delete();
        $this->service->flushCache();

        return response()->json(null, 204);
    }

    private function generateSlug(array $name, ?string $providedSlug = null, ?int $ignoreId = null): string
    {
        $base = $providedSlug ?: \Illuminate\Support\Str::slug($name['en'] ?? reset($name) ?? 'group');
        $base = $base ?: 'group';
        $slug = $base;
        $counter = 1;

        while (TargetGroup::query()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }
}
