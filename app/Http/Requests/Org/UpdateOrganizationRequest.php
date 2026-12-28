<?php

namespace App\Http\Requests\Org;

use App\Models\Organization;
use App\OrganizationType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrganizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        // صلاحية التعديل الفعلية يتحقق منها OrganizationPolicy داخل المتحكم.
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $types = array_map(
            static fn (OrganizationType $type): string => $type->value,
            OrganizationType::cases()
        );

        $organization = $this->route('organization');
        $existingCountryId = $organization instanceof Organization
            ? $organization->country_id
            : null;
        $countryId = $this->input('country_id', $existingCountryId);

        return [
            'name' => ['sometimes', 'array'],
            'name.ar' => ['required_with:name', 'string', 'max:255'],
            'name.en' => ['sometimes', 'nullable', 'string', 'max:255'],

            'type' => ['sometimes', Rule::in($types)],
            'country_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('countries', 'id'),
            ],
            'region_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('regions', 'id')
                    ->where(fn ($query) => $query->where('country_id', $countryId)),
            ],

            'registration_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:20'],
            'website' => ['sometimes', 'nullable', 'url', 'max:255'],
            'address' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'logo_path' => ['sometimes', 'nullable', 'string', 'max:255'],

            'description' => ['sometimes', 'nullable', 'array'],
            'description.ar' => ['sometimes', 'nullable', 'string'],
            'description.en' => ['sometimes', 'nullable', 'string'],
            'settings' => ['sometimes', 'nullable', 'array'],

            // حقول يديرها الخادم ولا يجوز للعميل تعديلها.
            'status' => ['prohibited'],
            'slug' => ['prohibited'],
            'created_by' => ['prohibited'],
            'verified_by' => ['prohibited'],
            'verified_at' => ['prohibited'],
        ];
    }
}
