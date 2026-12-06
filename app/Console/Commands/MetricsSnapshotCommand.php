<?php

namespace App\Console\Commands;

use App\Models\Country;
use App\Models\Organization;
use App\Models\Region;
use App\Services\Metrics\MetricSnapshotService;
use DateTimeImmutable;
use Illuminate\Console\Command;
use InvalidArgumentException;

class MetricsSnapshotCommand extends Command
{
    protected $signature = 'metrics:snapshot
        {--date= : Reference date in Y-m-d format (defaults to yesterday)}
        {--period=day : Period type: day, week, or month}
        {--country= : Optional country ID scope}
        {--region= : Optional region ID scope}
        {--organization= : Optional organization ID scope}
        {--metric=* : Optional metric key; may be repeated}';

    protected $description = 'Compute and persist Wave 1 metric snapshots';

    public function handle(MetricSnapshotService $metrics): int
    {
        try {
            $periodType = (string) $this->option('period');
            $dateOption = $this->option('date');
            $date = $dateOption === null || $dateOption === ''
                ? now()->subDay()->toDateString()
                : (string) $dateOption;
            $referenceDate = $this->parseDate($date);
            [$periodStart, $periodEnd] = $this->periodBounds($periodType, $referenceDate);

            $countryId = $this->optionalPositiveInteger('country');
            $regionId = $this->optionalPositiveInteger('region');
            $organizationId = $this->optionalPositiveInteger('organization');
            $this->validateScope($countryId, $regionId, $organizationId);

            $metricOptions = $this->option('metric');
            if (! \is_array($metricOptions) || ! array_is_list($metricOptions)) {
                throw new InvalidArgumentException('Metric filters must be supplied as metric keys.');
            }

            foreach ($metricOptions as $metricKey) {
                if (! \is_string($metricKey) || $metricKey === '') {
                    throw new InvalidArgumentException('Metric keys must be non-empty strings.');
                }
            }

            $scopes = $this->scopesForRun($countryId, $regionId, $organizationId);
            $rows = 0;

            foreach ($scopes as $metricScope) {
                $rows += $metrics->compute(
                    $periodType,
                    $periodStart,
                    $periodEnd,
                    $metricScope['country_id'],
                    $metricScope['region_id'],
                    $metricScope['organization_id'],
                    $metricOptions === [] ? null : $metricOptions,
                );
            }
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(
            'Metric snapshot rows upserted: '.$rows.' across '.\count($scopes)
                ." scope(s) ({$periodType}, {$periodStart} to {$periodEnd}).",
        );

        return self::SUCCESS;
    }

    private function optionalPositiveInteger(string $option): ?int
    {
        $value = $this->option($option);

        if ($value === null || $value === '') {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        if ($parsed === false || $parsed < 1) {
            throw new InvalidArgumentException("The --{$option} option must be a positive integer.");
        }

        return $parsed;
    }

    private function validateScope(
        ?int $countryId,
        ?int $regionId,
        ?int $organizationId,
    ): void {
        if ($countryId !== null && ! Country::query()->whereKey($countryId)->exists()) {
            throw new InvalidArgumentException('The --country option does not match an existing country.');
        }

        if ($regionId !== null && ! Region::query()->whereKey($regionId)->exists()) {
            throw new InvalidArgumentException('The --region option does not match an existing region.');
        }

        if (
            $countryId !== null
            && $regionId !== null
            && ! Region::query()
                ->whereKey($regionId)
                ->where('country_id', $countryId)
                ->exists()
        ) {
            throw new InvalidArgumentException('The selected region does not belong to the selected country.');
        }

        if (
            $organizationId !== null
            && ! Organization::query()->whereKey($organizationId)->exists()
        ) {
            throw new InvalidArgumentException('The --organization option does not match an existing organization.');
        }
    }

    /**
     * @return list<array{country_id: int|null, region_id: int|null, organization_id: int|null}>
     */
    private function scopesForRun(
        ?int $countryId,
        ?int $regionId,
        ?int $organizationId,
    ): array {
        if (
            $countryId !== null
            || $regionId !== null
            || $organizationId !== null
        ) {
            return [[
                'country_id' => $countryId,
                'region_id' => $regionId,
                'organization_id' => $organizationId,
            ]];
        }

        $scopes = [[
            'country_id' => null,
            'region_id' => null,
            'organization_id' => null,
        ]];

        foreach (Country::query()->orderBy('id')->pluck('id') as $countryId) {
            $scopes[] = [
                'country_id' => (int) $countryId,
                'region_id' => null,
                'organization_id' => null,
            ];
        }

        foreach (Region::query()->orderBy('id')->pluck('id') as $regionId) {
            $scopes[] = [
                'country_id' => null,
                'region_id' => (int) $regionId,
                'organization_id' => null,
            ];
        }

        foreach (Organization::query()->orderBy('id')->pluck('id') as $organizationId) {
            $scopes[] = [
                'country_id' => null,
                'region_id' => null,
                'organization_id' => (int) $organizationId,
            ];
        }

        return $scopes;
    }

    private function parseDate(string $date): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('The --date option must use a valid Y-m-d date.');
        }

        return $parsed;
    }

    /**
     * @return array{string, string}
     */
    private function periodBounds(string $periodType, DateTimeImmutable $date): array
    {
        return match ($periodType) {
            'day' => [$date->format('Y-m-d'), $date->format('Y-m-d')],
            'week' => $this->weekBounds($date),
            'month' => $this->monthBounds($date),
            default => throw new InvalidArgumentException(
                'The --period option must be one of: day, week, month.',
            ),
        };
    }

    /**
     * @return array{string, string}
     */
    private function weekBounds(DateTimeImmutable $date): array
    {
        $daysFromMonday = (int) $date->format('N') - 1;
        $start = $date->modify("-{$daysFromMonday} days");

        return [
            $start->format('Y-m-d'),
            $start->modify('+6 days')->format('Y-m-d'),
        ];
    }

    /**
     * @return array{string, string}
     */
    private function monthBounds(DateTimeImmutable $date): array
    {
        $start = $date->modify('first day of this month');

        return [
            $start->format('Y-m-d'),
            $start->modify('last day of this month')->format('Y-m-d'),
        ];
    }
}
