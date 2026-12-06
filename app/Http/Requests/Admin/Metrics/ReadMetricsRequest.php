<?php

namespace App\Http\Requests\Admin\Metrics;

use App\Models\MetricSnapshot;
use App\Models\Organization;
use App\Models\Region;
use App\Models\User;
use App\Policies\ScopeGuard;
use App\Services\Metrics\MetricRegistry;
use App\Services\Rbac\AccessResolver;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReadMetricsRequest extends FormRequest
{
    private const PERIODS = ['day', 'week', 'month'];

    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User
            && app(AccessResolver::class)->for($user)->has('metrics.view');
    }

    public function rules(): array
    {
        return [
            'keys' => ['required', 'array', 'list', 'min:1'],
            'keys.*' => ['required', 'string', Rule::in(app(MetricRegistry::class)->keys())],
            'period' => ['required', 'string', Rule::in(self::PERIODS)],
            'from' => ['nullable', 'required_with:to', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_with:from', 'date_format:Y-m-d'],
            'country' => ['nullable', 'integer', 'min:1', Rule::exists('countries', 'id')],
            'region' => ['nullable', 'integer', 'min:1', Rule::exists('regions', 'id')],
            'organization' => [
                'nullable',
                'integer',
                'min:1',
                Rule::exists('organizations', 'id')->whereNull('deleted_at'),
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->rejectLegacyScopeParameters($validator);

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if (! $this->validateDateRange($validator)) {
                return;
            }

            if (! $this->validateRegionCountry($validator)) {
                return;
            }

            if (! $this->validateOrganizationGeography($validator)) {
                return;
            }

            if (! $this->requestedScopeIsAuthorized()) {
                throw new AuthorizationException;
            }
        });
    }

    public function validated($key = null, $default = null)
    {
        if ($key !== null) {
            return parent::validated($key, $default);
        }

        $validated = parent::validated();
        foreach ([
            'country' => 'country_id',
            'region' => 'region_id',
            'organization' => 'organization_id',
        ] as $field => $column) {
            if (array_key_exists($field, $validated)) {
                $validated[$column] = $validated[$field];
                unset($validated[$field]);
            }
        }

        return $validated;
    }

    private function rejectLegacyScopeParameters(Validator $validator): void
    {
        foreach ([
            'country_id' => 'country',
            'region_id' => 'region',
            'organization_id' => 'organization',
        ] as $parameter => $field) {
            if ($this->exists($parameter)) {
                $validator->errors()->add($field, "The {$parameter} parameter is not accepted; use {$field} instead.");
            }
        }
    }

    private function validateDateRange(Validator $validator): bool
    {
        $from = $this->input('from');
        $to = $this->input('to');

        if ($from === null || $to === null) {
            return true;
        }

        $fromDate = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $toDate = DateTimeImmutable::createFromFormat('!Y-m-d', $to);

        if ($fromDate === false || $fromDate->format('Y-m-d') !== $from) {
            $validator->errors()->add('from', 'The from date must be a valid date in Y-m-d format.');

            return false;
        }

        if ($toDate === false || $toDate->format('Y-m-d') !== $to) {
            $validator->errors()->add('to', 'The to date must be a valid date in Y-m-d format.');

            return false;
        }

        if ($toDate < $fromDate) {
            $validator->errors()->add('to', 'The to date must be on or after the from date.');

            return false;
        }

        if ($toDate > $fromDate->modify('+1 year')) {
            $validator->errors()->add('to', 'The requested date range may not exceed one year.');

            return false;
        }

        return true;
    }

    private function validateRegionCountry(Validator $validator): bool
    {
        $countryId = $this->input('country');
        $regionId = $this->input('region');

        if (
            $countryId === null
            || $regionId === null
            || Region::query()
                ->whereKey($regionId)
                ->where('country_id', $countryId)
                ->exists()
        ) {
            return true;
        }

        $validator->errors()->add('region', 'The selected region does not belong to the selected country.');

        return false;
    }

    private function validateOrganizationGeography(Validator $validator): bool
    {
        $organizationId = $this->input('organization');
        if ($organizationId === null) {
            return true;
        }

        $organization = Organization::query()->find($organizationId);
        if ($organization === null) {
            $validator->errors()->add('organization', 'The selected organization is not available.');

            return false;
        }

        $organizationCountryId = $organization->getAttribute('country_id');
        $countryId = $this->input('country');
        if (
            $countryId !== null
            && $organizationCountryId !== null
            && (int) $organizationCountryId !== (int) $countryId
        ) {
            $validator->errors()->add('country', 'The selected country does not match the organization.');
        }

        $organizationRegionId = $organization->getAttribute('region_id');
        $regionId = $this->input('region');
        if (
            $regionId !== null
            && $organizationRegionId !== null
            && (int) $organizationRegionId !== (int) $regionId
        ) {
            $validator->errors()->add('region', 'The selected region does not match the organization.');
        }

        return $validator->errors()->isEmpty();
    }

    private function requestedScopeIsAuthorized(): bool
    {
        $user = $this->user();
        if (! $user instanceof User) {
            return false;
        }

        $countryId = $this->input('country');
        $regionId = $this->input('region');
        $organizationId = $this->input('organization');

        if ($regionId !== null && $countryId === null) {
            $countryId = Region::query()->whereKey($regionId)->value('country_id');
        }

        if ($organizationId !== null) {
            $organization = Organization::query()->find($organizationId);
            if ($organization === null) {
                return false;
            }

            $countryId ??= $organization->getAttribute('country_id');
            $regionId ??= $organization->getAttribute('region_id');
        }

        $requestedScope = new MetricSnapshot;
        $requestedScope->setAttribute('country_id', $countryId);
        $requestedScope->setAttribute('region_id', $regionId);
        $requestedScope->setAttribute('organization_id', $organizationId);

        return ScopeGuard::covers($user, $requestedScope, 'metrics.view');
    }
}
