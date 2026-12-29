<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTargetGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('course_taxonomy.manage') ?? false;
        // return true;
    }

    public function rules(): array
    {
        $groupId = $this->route('target_group')?->id;

        return [
            'name' => ['sometimes', 'array'],
            'name.ar' => ['sometimes', 'string', 'max:255'],
            'name.en' => ['sometimes', 'string', 'max:255'],
            'name.de' => ['nullable', 'string', 'max:255'],
            'slug' => [
                'sometimes', 'string', 'max:255',
                Rule::unique('target_groups', 'slug')->ignore($groupId),
            ],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
