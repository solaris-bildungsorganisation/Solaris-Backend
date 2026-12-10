<?php

namespace App\Services\Metrics;

use Carbon\CarbonImmutable;

final class UsersByStatusMetric extends AbstractMetric
{
    public function key(): string
    {
        return 'users.by_status';
    }

    public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array {
        return $this->groupedMeasurements(
            $this->usersQuery($countryId, $regionId, $organizationId)
                ->where('users.created_at', '<=', CarbonImmutable::parse($periodEnd)->endOfDay()),
            'users.status',
            'status',
        );
    }
}
