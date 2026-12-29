<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTargetGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('course_taxonomy.manage') ?? false;
        // return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'array'],
            'name.ar' => ['required', 'string', 'max:255'],
            'name.en' => ['required', 'string', 'max:255'],
            'name.de' => ['nullable', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'unique:target_groups,slug'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
