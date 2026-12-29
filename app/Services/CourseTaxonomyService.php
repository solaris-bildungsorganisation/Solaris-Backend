<?php

namespace App\Services;

use App\Models\CourseCategory;
use App\Models\TargetGroup;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class CourseTaxonomyService
{
    private const CACHE_KEY_CATEGORIES = 'course_taxonomy.categories.tree';
    private const CACHE_KEY_TARGET_GROUPS = 'course_taxonomy.target_groups.active';
    private const CACHE_TTL = 3600;

  
    public function activeCategoriesTree(string $locale): array
    {
        $cacheKey = self::CACHE_KEY_CATEGORIES.'.'.$locale;

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($locale) {
            $categories = CourseCategory::query()
                ->where('is_active', true)
                ->whereNull('parent_id')
                ->orderBy('position')
                ->with(['children' => function ($q) {
                    $q->where('is_active', true)->orderBy('position');
                }])
                ->get();

            return $categories->map(fn (CourseCategory $category) => [
                'uuid' => $category->uuid,
                'name' => $category->getTranslation('name', $locale),
                'slug' => $category->slug,
                'position' => $category->position,
                'children' => $category->children->map(fn (CourseCategory $child) => [
                    'uuid' => $child->uuid,
                    'name' => $child->getTranslation('name', $locale),
                    'slug' => $child->slug,
                    'position' => $child->position,
                ])->values()->all(),
            ])->values()->all();
        });
    }

    /**
     * الفئات المستهدفة النشطة فقط.
     */
    public function activeTargetGroups(string $locale): array
    {
        $cacheKey = self::CACHE_KEY_TARGET_GROUPS.'.'.$locale;

        return Cache::remember($cacheKey, self::CACHE_TTL, function () use ($locale) {
            return TargetGroup::query()
                ->where('is_active', true)
                ->orderBy('slug')
                ->get()
                ->map(fn (TargetGroup $group) => [
                    'uuid' => $group->uuid,
                    'name' => $group->getTranslation('name', $locale),
                    'slug' => $group->slug,
                ])->values()->all();
        });
    }


    public function generateSlug(array $name, ?string $providedSlug = null, ?int $ignoreId = null): string
    {
        $base = $providedSlug ?: Str::slug($name['en'] ?? reset($name) ?? 'category');
        $base = $base ?: 'category';

        $slug = $base;
        $counter = 1;

        while ($this->slugExists($slug, $ignoreId)) {
            $slug = $base.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    private function slugExists(string $slug, ?int $ignoreId = null): bool
    {
        $query = CourseCategory::query()->where('slug', $slug);
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        return $query->exists();
    }


    public function wouldCreateCycle(CourseCategory $category, ?int $parentId): bool
    {
        if ($parentId === null) {
            return false;
        }

        if ($parentId === $category->id) {
            return true;
        }

        $parent = CourseCategory::find($parentId);
        return $parent && $parent->parent_id === $category->id;
    }


    public function flushCache(): void
    {
        foreach (['ar', 'en', 'de'] as $locale) {
            Cache::forget(self::CACHE_KEY_CATEGORIES.'.'.$locale);
            Cache::forget(self::CACHE_KEY_TARGET_GROUPS.'.'.$locale);
        }
    }
}
