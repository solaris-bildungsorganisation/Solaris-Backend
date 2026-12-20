<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Metrics\ReadMetricsRequest;
use App\Http\Resources\MetricSnapshotResource;
use App\Models\MetricSnapshot;
use App\Services\Metrics\MetricRegistry;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Collection;
use OpenApi\Attributes as OA;

class MetricController extends Controller
{
    #[OA\Get(
        path: '/v1/admin/metrics',
        operationId: 'adminMetricsIndex',
        tags: ['Admin - Metrics'],
        summary: 'Read metric snapshots',
        description: 'Requires the metrics.view permission. Country and region scopes are limited to the caller’s authorized scope.',
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'keys[]', in: 'query', required: true, description: 'Wave 1 metric keys.', style: 'form', explode: true, schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string', enum: ['users.active', 'users.registered', 'users.by_status', 'users.by_context', 'orgs.active', 'orgs.by_type', 'account_requests.pending']))),
            new OA\Parameter(name: 'period', in: 'query', required: true, schema: new OA\Schema(type: 'string', enum: ['day', 'week', 'month'])),
            new OA\Parameter(name: 'from', in: 'query', required: false, description: 'Inclusive Y-m-d date. Defaults to one year before to; range is at most one year.', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'to', in: 'query', required: false, description: 'Inclusive Y-m-d date; defaults to yesterday. Range is at most one year.', schema: new OA\Schema(type: 'string', format: 'date')),
            new OA\Parameter(name: 'country', in: 'query', required: false, description: 'Country ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'region', in: 'query', required: false, description: 'Region ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
            new OA\Parameter(name: 'organization', in: 'query', required: false, description: 'Organization ID.', schema: new OA\Schema(type: 'integer', minimum: 1)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Metric time series and effective date and scope metadata.',
                content: new OA\JsonContent(
                    type: 'object',
                    required: ['data', 'meta'],
                    example: [
                        'data' => [
                            [
                                'metric_key' => 'users.by_status',
                                'period_type' => 'month',
                                'aggregation' => 'last',
                                'scope' => [
                                    'country_id' => 1,
                                    'region_id' => 12,
                                    'organization_id' => null,
                                ],
                                'dimensions' => ['status' => 'active'],
                                'series' => [
                                    [
                                        'period_start' => '2025-01-01',
                                        'period_end' => '2025-01-31',
                                        'snapshot_date' => '2025-01-31',
                                        'value' => '125.0000',
                                    ],
                                    [
                                        'period_start' => '2025-02-01',
                                        'period_end' => '2025-02-28',
                                        'snapshot_date' => '2025-02-28',
                                        'value' => '132.0000',
                                    ],
                                ],
                            ],
                        ],
                        'meta' => [
                            'period' => 'month',
                            'from' => '2025-01-01',
                            'to' => '2025-02-28',
                            'source_period_type' => 'day',
                            'scope' => [
                                'country_id' => 1,
                                'region_id' => 12,
                                'organization_id' => null,
                            ],
                        ],
                    ],
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'array',
                            items: new OA\Items(
                                type: 'object',
                                properties: [
                                    new OA\Property(property: 'metric_key', type: 'string'),
                                    new OA\Property(property: 'period_type', type: 'string'),
                                    new OA\Property(property: 'aggregation', type: 'string', enum: ['sum', 'last']),
                                    new OA\Property(property: 'scope', type: 'object', description: 'country_id, region_id and organization_id (integer or null).'),
                                    new OA\Property(property: 'dimensions', type: 'object', additionalProperties: new OA\AdditionalProperties(type: 'string')),
                                    new OA\Property(property: 'series', type: 'array', items: new OA\Items(type: 'object', properties: [
                                        new OA\Property(property: 'period_start', type: 'string', format: 'date'),
                                        new OA\Property(property: 'period_end', type: 'string', format: 'date'),
                                        new OA\Property(property: 'snapshot_date', type: 'string', format: 'date'),
                                        new OA\Property(property: 'value', type: 'string', example: '12.0000'),
                                    ])),
                                ],
                            ),
                        ),
                        new OA\Property(
                            property: 'meta',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'period', type: 'string'),
                                new OA\Property(property: 'from', type: 'string', format: 'date'),
                                new OA\Property(property: 'to', type: 'string', format: 'date'),
                                new OA\Property(property: 'source_period_type', type: 'string', example: 'day'),
                                new OA\Property(property: 'scope', type: 'object', description: 'country_id, region_id and organization_id (integer or null).'),
                            ],
                        ),
                    ],
                ),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
            new OA\Response(response: 403, ref: '#/components/responses/Forbidden'),
            new OA\Response(response: 404, ref: '#/components/responses/NotFound'),
            new OA\Response(response: 422, ref: '#/components/responses/ValidationError'),
        ],
    )]
    public function index(ReadMetricsRequest $request): AnonymousResourceCollection
    {
        $filters = $request->validated();
        $to = new DateTimeImmutable($filters['to'] ?? now()->subDay()->toDateString());
        $from = new DateTimeImmutable($filters['from'] ?? $to->modify('-1 year')->format('Y-m-d'));

        $query = MetricSnapshot::query()
            ->whereIn('metric_key', $filters['keys'])
            ->where('period_type', 'day')
            ->whereBetween('period_start', [$from->format('Y-m-d'), $to->format('Y-m-d')]);

        foreach (['country_id', 'region_id', 'organization_id'] as $column) {
            $id = $filters[$column] ?? null;
            $id === null ? $query->whereNull($column) : $query->where($column, $id);
        }

        $snapshots = $query
            ->orderBy('metric_key')
            ->orderBy('dimensions_hash')
            ->orderBy('period_start')
            ->get([
                'metric_key', 'period_start', 'country_id', 'region_id',
                'organization_id', 'dimensions', 'dimensions_hash', 'value',
            ]);

        return MetricSnapshotResource::collection($this->series($snapshots, $filters['period']))
            ->additional(['meta' => [
                'period' => $filters['period'],
                'from' => $from->format('Y-m-d'),
                'to' => $to->format('Y-m-d'),
                'source_period_type' => 'day',
                'scope' => [
                    'country_id' => isset($filters['country_id']) ? (int) $filters['country_id'] : null,
                    'region_id' => isset($filters['region_id']) ? (int) $filters['region_id'] : null,
                    'organization_id' => isset($filters['organization_id']) ? (int) $filters['organization_id'] : null,
                ],
            ]]);
    }

    /** @param Collection<int, MetricSnapshot> $snapshots
     * @return list<array<string, mixed>>
     */
    private function series(Collection $snapshots, string $period): array
    {
        $groups = [];
        $metrics = [];

        foreach (app(MetricRegistry::class)->resolve($snapshots->pluck('metric_key')->unique()->all()) as $metric) {
            $metrics[$metric->key()] = $metric;
        }

        foreach ($snapshots as $snapshot) {
            $key = (string) $snapshot->metric_key;
            $date = (string) $snapshot->getRawOriginal('period_start');
            [$start, $end] = $this->bucketBounds($date, $period);
            $aggregation = $metrics[$key]->aggregation();
            $identity = json_encode([
                $key,
                $snapshot->country_id,
                $snapshot->region_id,
                $snapshot->organization_id,
                $snapshot->dimensions_hash,
            ], JSON_THROW_ON_ERROR);

            $groups[$identity] ??= [
                'metric_key' => $key,
                'period_type' => $period,
                'aggregation' => $aggregation,
                'scope' => [
                    'country_id' => $snapshot->country_id,
                    'region_id' => $snapshot->region_id,
                    'organization_id' => $snapshot->organization_id,
                ],
                'dimensions' => $snapshot->dimensions ?? [],
                'series' => [],
            ];

            $point = &$groups[$identity]['series'][$start];
            $point ??= ['period_start' => $start, 'period_end' => $end, 'value' => '0.0000'];
            $value = (string) $snapshot->getRawOriginal('value');

            if ($aggregation === 'sum') {
                $point['value'] = BigDecimal::of($point['value'])->plus($value)->toScale(4)->__toString();
            } else {
                $point['value'] = $value;
                $point['snapshot_date'] = $date;
            }
            unset($point);
        }

        foreach ($groups as &$group) {
            $group['series'] = array_values($group['series']);
        }
        unset($group);

        return array_values($groups);
    }

    /** @return array{string, string} */
    private function bucketBounds(string $date, string $period): array
    {
        $day = new DateTimeImmutable($date);

        if ($period === 'week') {
            $start = $day->modify('-'.((int) $day->format('N') - 1).' days');

            return [$start->format('Y-m-d'), $start->modify('+6 days')->format('Y-m-d')];
        }

        if ($period === 'month') {
            return [
                $day->modify('first day of this month')->format('Y-m-d'),
                $day->modify('last day of this month')->format('Y-m-d'),
            ];
        }

        return [$day->format('Y-m-d'), $day->format('Y-m-d')];
    }
}
