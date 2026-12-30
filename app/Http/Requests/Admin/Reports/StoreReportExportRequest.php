<?php

namespace App\Http\Requests\Admin\Reports;

use App\Reports\ReportRegistry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReportExportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // الصلاحية بتتفحص بالـ Controller عبر الـ Policy
    }

    public function rules(): array
    {
        return [
            'report_key' => ['required', 'string', Rule::in(app(ReportRegistry::class)->keys())],
            'format' => ['required', 'string', Rule::in(['xlsx', 'csv'])],
            'filters' => ['sometimes', 'array'],
            'filters.country_id' => ['sometimes', 'integer', 'exists:countries,id'],
            'filters.region_id' => ['sometimes', 'integer', 'exists:regions,id'],
        ];
    }
}
