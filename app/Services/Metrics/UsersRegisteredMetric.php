<?php

namespace App\Services\Metrics;

final class UsersRegisteredMetric extends AbstractMetric
{
    public function key(): string
    {
        return 'users.registered';
    }

    public function aggregation(): string
    {
        return 'sum';
    }

    public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array {
        $count = $this->usersQuery($countryId, $regionId, $organizationId)
            ->whereBetween('users.created_at', [
                $periodStart.' 00:00:00',
                $periodEnd.' 23:59:59',
            ])
            ->count();

        return [$this->measurement($count)];
    }
}
