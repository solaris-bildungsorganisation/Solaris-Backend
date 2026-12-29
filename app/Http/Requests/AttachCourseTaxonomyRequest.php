<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class AttachCourseTaxonomyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('courses.update') ?? false;
        // return true;
    }

    public function rules(): array
    {
        return [
            'category_ids' => ['sometimes', 'array'],
            'category_ids.*' => ['string', 'exists:course_categories,uuid'],
            'target_group_ids' => ['sometimes', 'array'],
            'target_group_ids.*' => ['string', 'exists:target_groups,uuid'],
        ];
    }
}
