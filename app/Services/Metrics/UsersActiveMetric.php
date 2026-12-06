<?php

namespace App\Services\Metrics;

use Carbon\CarbonImmutable;

final class UsersActiveMetric extends AbstractMetric
{
    public function key(): string
    {
        return 'users.active';
    }

    public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array {
        $count = $this->usersQuery($countryId, $regionId, $organizationId)
            ->where('users.created_at', '<=', CarbonImmutable::parse($periodEnd)->endOfDay())
            ->where('users.status', 'active')
            ->count();

        return [$this->measurement($count)];
    }
}
