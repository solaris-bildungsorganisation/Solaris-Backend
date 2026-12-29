<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CourseCategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = $request->header('Accept-Language', 'ar');

        return [
            'uuid' => $this->uuid,
            'name' => $this->getTranslation('name', $locale),
            'slug' => $this->slug,
            'is_active' => $this->is_active,
            'position' => $this->position,
            'parent_id' => $this->parent_id,
            'children' => CourseCategoryResource::collection($this->whenLoaded('children')),
        ];
    }
}
