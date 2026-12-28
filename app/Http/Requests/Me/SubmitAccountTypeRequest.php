<?php

namespace App\Http\Requests\Me;

use Illuminate\Foundation\Http\FormRequest;

class SubmitAccountTypeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('account_type_requests.create_own') ?? false;
    }

    public function rules(): array
    {
        return [
            'requested_role_id' => [
                'required',
                'integer',
                'exists:roles,id',
            ],
            'organization_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:organizations,id',
            ],
            'region_id' => [
                'sometimes',
                'nullable',
                'integer',
                'exists:regions,id',
            ],
            'purpose' => [
                'required',
                'string',
                'max:5000',
            ],
            'attachments' => [
                'sometimes',
                'nullable',
                'array',
                'max:10',
            ],
            'attachments.*' => [
                'string',
                'max:2048',
            ],
        ];
    }
}
