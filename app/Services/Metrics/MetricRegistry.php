<?php

namespace App\Services\Metrics;

use InvalidArgumentException;

final class MetricRegistry
{
    /**
     * @var array<string, AbstractMetric>
     */
    private array $metrics;

    public function __construct()
    {
        $registeredMetrics = [
            new UsersActiveMetric,
            new UsersRegisteredMetric,
            new UsersByStatusMetric,
            new UsersByContextMetric,
            new OrganizationsActiveMetric,
            new OrganizationsByTypeMetric,
            new AccountRequestsPendingMetric,
        ];
        $this->metrics = [];

        foreach ($registeredMetrics as $metric) {
            $this->metrics[$metric->key()] = $metric;
        }
    }

    /**
     * @param  list<string>|null  $requestedKeys
     * @return list<AbstractMetric>
     */
    public function resolve(?array $requestedKeys = null): array
    {
        $keys = $requestedKeys ?? array_keys($this->metrics);
        $resolved = [];

        foreach (array_values(array_unique($keys)) as $key) {
            if (! \is_string($key) || ! isset($this->metrics[$key])) {
                throw new InvalidArgumentException('Unknown metric key: '.(string) $key);
            }

            $resolved[] = $this->metrics[$key];
        }

        return $resolved;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->metrics);
    }
}
