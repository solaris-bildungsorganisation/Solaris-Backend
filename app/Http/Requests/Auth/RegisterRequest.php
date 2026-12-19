<?php

namespace App\Http\Requests\Auth;

use App\Models\Region;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RegisterRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
 {
 return [
 'first_name' => ['required', 'string', 'max:100'],
 'last_name' => ['required', 'string', 'max:100'],
 'display_name' => ['nullable', 'string', 'max:150'],
 'email' =>
 ['nullable', 'required_without:phone',
  'email', 'unique:users,email'],
'phone' => [
    'required_without:email',
    'nullable',
    'string',
    'regex:/^\+?[0-9]{7,15}$/',
    'unique:users,phone',
],
'account_type' => ['nullable', 'string'],
'country_id' => ['sometimes', 'nullable', 'integer', Rule::exists('countries', 'id')->where('is_active', true)],
'region_id' => ['sometimes', 'nullable', 'integer', Rule::exists('regions', 'id')->where('is_active', true)],
'password' => ['required', 'string', 'min:12', 'confirmed'],
];
}

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $countryId = $this->input('country_id');
            $regionId = $this->input('region_id');

            if (($countryId === null) !== ($regionId === null)) {
                $validator->errors()->add(
                    $countryId === null ? 'country_id' : 'region_id',
                    'يجب تحديد الدولة والمنطقة معًا.',
                );

                return;
            }

            if ($countryId !== null && $regionId !== null
                && ! Region::query()
                    ->whereKey($regionId)
                    ->where('country_id', $countryId)
                    ->exists()) {
                $validator->errors()->add('region_id', 'المنطقة المحددة لا تتبع الدولة المحددة.');
            }
        });
    }

}

