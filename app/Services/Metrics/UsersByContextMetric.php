<?php

namespace App\Services\Metrics;

use Carbon\CarbonImmutable;

final class UsersByContextMetric extends AbstractMetric
{
    public function key(): string
    {
        return 'users.by_context';
    }

    public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array {
        $query = $this->usersQuery($countryId, $regionId, $organizationId)
            ->join('user_contexts as uc', 'uc.user_id', '=', 'users.id')
            ->join('contexts', 'contexts.id', '=', 'uc.context_id')
            ->where('uc.status', 'active')
            ->where('users.created_at', '<=', CarbonImmutable::parse($periodEnd)->endOfDay());

        return $this->groupedMeasurements(
            $query,
            'contexts.key',
            'context',
            'COUNT(DISTINCT users.id)',
        );
    }
}
