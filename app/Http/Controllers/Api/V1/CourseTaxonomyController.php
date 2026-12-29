<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AttachCourseTaxonomyRequest;
use App\Models\Course;
use App\Models\CourseCategory;
use App\Models\TargetGroup;
use Illuminate\Http\JsonResponse;

class CourseTaxonomyController extends Controller
{

    public function attach(AttachCourseTaxonomyRequest $request, Course $course): JsonResponse
    {
        $categoryIds = $request->validated('category_ids', []);
        $targetGroupIds = $request->validated('target_group_ids', []);


        if (!empty($categoryIds)) {
            $activeCount = CourseCategory::whereIn('uuid', $categoryIds)->where('is_active', true)->count();
            if ($activeCount !== count($categoryIds)) {
                return response()->json(['message' => 'All categories must be active.'], 422);
            }
        }


        if (!empty($targetGroupIds)) {
            $activeCount = TargetGroup::whereIn('uuid', $targetGroupIds)->where('is_active', true)->count();
            if ($activeCount !== count($targetGroupIds)) {
                return response()->json(['message' => 'All target groups must be active.'], 422);
            }
        }

        $categoryDbIds = CourseCategory::whereIn('uuid', $categoryIds)->pluck('id')->all();
        $groupDbIds = TargetGroup::whereIn('uuid', $targetGroupIds)->pluck('id')->all();

        $course->categories()->sync($categoryDbIds);
        $course->targetGroups()->sync($groupDbIds);

        return response()->json(['message' => 'Taxonomy attached successfully.']);
    }
}
