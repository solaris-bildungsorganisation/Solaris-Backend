<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCourseCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('course_taxonomy.manage') ?? false;
        // return true;
    }

    public function rules(): array
    {
        $categoryId = $this->route('course_category')?->id;

        return [
            'parent_id' => ['nullable', 'integer', 'exists:course_categories,id'],
            'name' => ['sometimes', 'array'],
            'name.ar' => ['sometimes', 'string', 'max:255'],
            'name.en' => ['sometimes', 'string', 'max:255'],
            'name.de' => ['nullable', 'string', 'max:255'],
            'slug' => [
                'sometimes', 'string', 'max:255',
                Rule::unique('course_categories', 'slug')->ignore($categoryId),
            ],
            'is_active' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0'],
        ];
    }
}
