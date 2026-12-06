<?php

namespace App\Services\Metrics;

use App\Models\MetricSnapshot;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

final class MetricSnapshotService
{
    private const PERIOD_TYPES = ['day', 'week', 'month'];

    public function __construct(private readonly MetricRegistry $registry) {}

    /**
     * @param  list<string>|null  $metricKeys
     *
     * @throws JsonException
     */
    public function compute(
        string $periodType,
        string $periodStart,
        string $periodEnd,
        ?int $countryId = null,
        ?int $regionId = null,
        ?int $organizationId = null,
        ?array $metricKeys = null,
    ): int {
        $this->validatePeriod($periodType, $periodStart, $periodEnd);
        $computedAt = now();
        $rows = [];

        foreach ($this->registry->resolve($metricKeys) as $metric) {
            foreach ($metric->calculate(
                $periodStart,
                $periodEnd,
                $countryId,
                $regionId,
                $organizationId,
            ) as $measurement) {
                $dimensions = $measurement['dimensions'];
                ksort($dimensions, SORT_STRING);
                $encodedDimensions = $dimensions === []
                    ? '{}'
                    : json_encode(
                        $dimensions,
                        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                    );

                $rows[] = [
                    'metric_key' => $metric->key(),
                    'period_type' => $periodType,
                    'period_start' => $periodStart,
                    'period_end' => $periodEnd,
                    'country_id' => $countryId,
                    'region_id' => $regionId,
                    'organization_id' => $organizationId,
                    'dimensions' => $encodedDimensions,
                    'dimensions_hash' => $dimensions === [] ? '' : hash('sha256', $encodedDimensions),
                    'value' => $measurement['value'],
                    'computed_at' => $computedAt,
                ];
            }
        }

        if ($rows === []) {
            return 0;
        }

        MetricSnapshot::query()->upsert(
            $rows,
            ['snapshot_key'],
            ['period_end', 'dimensions', 'dimensions_hash', 'value', 'computed_at'],
        );

        return \count($rows);
    }

    private function validatePeriod(string $type, string $start, string $end): void
    {
        if (! \in_array($type, self::PERIOD_TYPES, true)) {
            throw new InvalidArgumentException("Unsupported metric period type: {$type}");
        }

        $startDate = $this->parseDate($start);
        $endDate = $this->parseDate($end);

        if ($endDate < $startDate) {
            throw new InvalidArgumentException('Metric period end must be on or after its start.');
        }
    }

    private function parseDate(string $date): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("Metric period dates must use Y-m-d format: {$date}");
        }

        return $parsed;
    }
}
