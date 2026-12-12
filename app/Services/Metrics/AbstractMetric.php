<?php

namespace App\Services\Metrics;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

abstract class AbstractMetric
{
    private const ACTIVE_MEMBERSHIP_STATUS = 'active';

    abstract public function key(): string;

    public function aggregation(): string
    {
        return 'last';
    }

    /**
     * @return list<array{dimensions: array<string, string>, value: int|float}>
     */
    abstract public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array;

    protected function usersQuery(
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): Builder {
        $query = User::query();

        if ($countryId !== null) {
            $query->where('users.country_id', $countryId);
        }

        if ($regionId !== null) {
            $query->where('users.region_id', $regionId);
        }

        if ($organizationId !== null) {
            $query->whereExists(function (QueryBuilder $memberships) use ($organizationId): void {
                $memberships
                    ->selectRaw('1')
                    ->from('organization_memberships')
                    ->whereColumn('organization_memberships.user_id', 'users.id')
                    ->where('organization_memberships.organization_id', $organizationId)
                    ->where('organization_memberships.status', self::ACTIVE_MEMBERSHIP_STATUS);
            });
        }

        return $query;
    }

    protected function organizationsQuery(
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): Builder {
        $query = Organization::query();

        if ($countryId !== null) {
            $query->where('organizations.country_id', $countryId);
        }

        if ($regionId !== null) {
            $query->where('organizations.region_id', $regionId);
        }

        if ($organizationId !== null) {
            $query->where('organizations.id', $organizationId);
        }

        return $query;
    }

    /**
     * @return list<array{dimensions: array<string, string>, value: int|float}>
     */
    protected function groupedMeasurements(
        Builder $query,
        string $groupColumn,
        string $dimensionKey,
        string $aggregate = 'COUNT(*)',
    ): array {
        $groups = $query
            ->selectRaw("{$groupColumn} AS dimension_value, {$aggregate} AS aggregate_value")
            ->groupBy($groupColumn)
            ->orderBy($groupColumn)
            ->get();
        $measurements = [];

        foreach ($groups as $group) {
            $measurements[] = $this->measurement(
                (int) $group->aggregate_value,
                [$dimensionKey => (string) $group->dimension_value],
            );
        }

        return $measurements;
    }

    /**
     * @param  array<string, string>  $dimensions
     * @return array{dimensions: array<string, string>, value: int|float}
     */
    protected function measurement(int|float $value, array $dimensions = []): array
    {
        return [
            'dimensions' => $dimensions,
            'value' => $value,
        ];
    }
}
