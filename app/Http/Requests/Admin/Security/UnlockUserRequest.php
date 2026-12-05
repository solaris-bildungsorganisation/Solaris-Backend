<?php

namespace App\Http\Requests\Admin\Security;

use Illuminate\Foundation\Http\FormRequest;

/** SEC-06 — POST /admin/users/{user}/unlock: السبب إلزامي ويُحفظ في activity_log. */
class UnlockUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'سبب فك القفل مطلوب.',
        ];
    }
}
