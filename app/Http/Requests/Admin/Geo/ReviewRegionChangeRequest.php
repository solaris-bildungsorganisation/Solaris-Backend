<?php

namespace App\Http\Requests\Admin\Geo;

use App\Models\UserRegionChange;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class ReviewRegionChangeRequest extends FormRequest
{
    public function authorize(): Response|bool
    {
        $change = $this->route('request');

        if (! $change instanceof UserRegionChange || $this->user() === null) {
            return false;
        }

        return Gate::forUser($this->user())->inspect('review', $change);
    }

    public function rules(): array
    {
        return [
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'notes' => ['required_if:decision,reject', 'nullable', 'string', 'max:2000'],
        ];
    }
}
