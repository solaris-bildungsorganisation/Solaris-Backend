<?php

namespace App\Services\Metrics;

use Carbon\CarbonImmutable;

final class OrganizationsByTypeMetric extends AbstractMetric
{
    public function key(): string
    {
        return 'orgs.by_type';
    }

    public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array {
        return $this->groupedMeasurements(
            $this->organizationsQuery($countryId, $regionId, $organizationId)
                ->where('organizations.created_at', '<=', CarbonImmutable::parse($periodEnd)->endOfDay()),
            'organizations.type',
            'type',
        );
    }
}
