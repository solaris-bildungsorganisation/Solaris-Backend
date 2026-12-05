<?php

namespace App\Http\Requests\Admin\Geo;

use App\Models\UserRegionChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewRegionChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $change = $this->route('request');

        return $change instanceof UserRegionChange
            && ($this->user()?->can('review', $change) ?? false);
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'notes' => ['required_if:decision,reject', 'nullable', 'string', 'max:2000'],
        ];
    }
}
