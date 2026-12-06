<?php

namespace App\Services\Metrics;

use App\OrganizationStatus;
use Carbon\CarbonImmutable;

final class OrganizationsActiveMetric extends AbstractMetric
{
    public function key(): string
    {
        return 'orgs.active';
    }

    public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array {
        $count = $this->organizationsQuery($countryId, $regionId, $organizationId)
            ->where('organizations.created_at', '<=', CarbonImmutable::parse($periodEnd)->endOfDay())
            ->where('organizations.status', OrganizationStatus::Active->value)
            ->count();

        return [$this->measurement($count)];
    }
}
