<?php

namespace App\Http\Requests\Admin\Security;

use App\Services\Admin\SecurityMonitoringService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** SEC-06 — فلاتر GET /admin/security/events. الصلاحية تُفحص في الـ Controller (AuthEventPolicy). */
class ListSecurityEventsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'event' => ['sometimes', 'string', Rule::in(SecurityMonitoringService::KNOWN_EVENTS)],
            'user' => ['sometimes', 'string', 'uuid'],
            'ip' => ['sometimes', 'string', 'ip'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
