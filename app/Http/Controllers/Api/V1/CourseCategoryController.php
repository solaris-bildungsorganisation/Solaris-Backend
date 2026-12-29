<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreCourseCategoryRequest;
use App\Http\Requests\UpdateCourseCategoryRequest;
use App\Http\Resources\CourseCategoryResource;
use App\Models\CourseCategory;
use App\Services\CourseTaxonomyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseCategoryController extends Controller
{
    public function __construct(private CourseTaxonomyService $service) {}

    /**
     * GET /course-categories — عام، الشجرة النشطة فقط، مترجمة، مع كاش.
     */
    public function publicTree(Request $request): JsonResponse
    {
        $locale = $request->header('Accept-Language', 'ar');
        return response()->json([
            'data' => $this->service->activeCategoriesTree($locale),
        ]);
    }

    /**
     * POST /admin/course-categories
     */
    public function store(StoreCourseCategoryRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['slug'] = $this->service->generateSlug($data['name'], $data['slug'] ?? null);
        $data['is_active'] = $data['is_active'] ?? true;
        $data['position'] = $data['position'] ?? 0;

        $category = CourseCategory::create($data);
        $this->service->flushCache();

        return (new CourseCategoryResource($category))->response()->setStatusCode(201);
    }

    /**
     * PATCH /admin/course-categories/{course_category}
     */
    public function update(UpdateCourseCategoryRequest $request, CourseCategory $courseCategory): JsonResponse
    {
        $data = $request->validated();

        if (isset($data['parent_id']) && $this->service->wouldCreateCycle($courseCategory, $data['parent_id'])) {
            return response()->json(['message' => 'Invalid parent category.'], 422);
        }

        if (isset($data['name']) && !isset($data['slug'])) {
            $data['slug'] = $this->service->generateSlug($data['name'], null, $courseCategory->id);
        }

        $courseCategory->update($data);
        $this->service->flushCache();

        return (new CourseCategoryResource($courseCategory))->response();
    }

    /**
     * DELETE /admin/course-categories/{course_category}
     */
    public function destroy(CourseCategory $courseCategory): JsonResponse
    {
        if ($courseCategory->courses()->exists()) {
            return response()->json(['message' => 'Cannot delete a category linked to courses.'], 422);
        }

        $courseCategory->delete();
        $this->service->flushCache();

        return response()->json(null, 204);
    }
}
