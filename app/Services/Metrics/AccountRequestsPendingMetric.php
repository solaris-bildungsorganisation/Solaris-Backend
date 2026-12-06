<?php

namespace App\Services\Metrics;

use App\Models\AccountTypeRequest;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class AccountRequestsPendingMetric extends AbstractMetric
{
    private const PENDING_STATUS = 'pending';

    public function key(): string
    {
        return 'account_requests.pending';
    }

    public function calculate(
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
    ): array {
        $query = AccountTypeRequest::query()
            ->where('status', self::PENDING_STATUS)
            ->where(
                'account_type_requests.created_at',
                '<=',
                CarbonImmutable::parse($periodEnd)->endOfDay(),
            )
            ->whereHas('user', function (Builder $userQuery) use ($countryId): void {
                if ($countryId !== null) {
                    $userQuery->where('country_id', $countryId);
                }
            });

        if ($organizationId !== null) {
            $query->where('organization_id', $organizationId);
        }

        if ($regionId !== null) {
            $query->where('region_id', $regionId);
        }

        return [$this->measurement($query->count())];
    }
}
