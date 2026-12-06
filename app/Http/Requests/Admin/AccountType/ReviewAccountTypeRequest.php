<?php

namespace App\Http\Requests\Admin\AccountType;

use App\Models\AccountTypeRequest as AccountTypeRequestModel;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewAccountTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $request = $this->route('request');

        return $request instanceof AccountTypeRequestModel
            && $this->user()?->can('review', $request) === true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'decision' => ['required', 'string', Rule::in(['approve', 'reject'])],
            'review_note' => [
                Rule::requiredIf(fn () => $this->input('decision') === 'reject'),
                'nullable', 'string', 'max:5000',
            ],
        ];
    }
}
