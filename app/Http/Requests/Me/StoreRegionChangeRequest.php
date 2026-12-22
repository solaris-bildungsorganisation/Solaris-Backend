<?php

namespace App\Http\Requests\Me;

use App\Models\Region;
use App\Models\UserRegionChange;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreRegionChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', UserRegionChange::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'new_country_id' => ['required', 'integer', 'exists:countries,id'],
            'new_region_id' => ['required', 'integer', 'exists:regions,id'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $user = $this->user();
            $data = $validator->getData();
            $countryId = $data['new_country_id'] ?? null;
            $regionId = $data['new_region_id'] ?? null;

            if ($user === null) {
                return;
            }

            if ($countryId !== null && $regionId !== null) {
                $region = Region::query()->find($regionId);
                if ($region === null || (int) $region->country_id !== (int) $countryId) {
                    $validator->errors()->add('new_region_id', 'المنطقة المحددة لا تتبع الدولة المحددة.');
                }

                if ((int) $user->country_id === (int) $countryId && (int) $user->region_id === (int) $regionId) {
                    $validator->errors()->add('new_region_id', 'يجب أن تختلف المنطقة الجديدة عن منطقتك الحالية.');
                }
            }

            if ($user->regionChanges()->where('status', 'pending')->exists()) {
                $validator->errors()->add('region_change', 'لديك طلب تغيير منطقة قيد المراجعة بالفعل.');
            }
        });
    }
}
