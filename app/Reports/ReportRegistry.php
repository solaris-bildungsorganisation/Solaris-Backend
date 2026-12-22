<?php

namespace App\Reports;

use InvalidArgumentException;

class ReportRegistry
{
    /** @var array<string, ReportDefinition> */
    private array $reports = [];

    public function __construct()
    {
        foreach ([new UsersReport, new OrganizationsReport] as $report) {
            $this->reports[$report->key()] = $report;
        }
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->reports);
    }

    public function has(string $key): bool
    {
        return isset($this->reports[$key]);
    }

    public function get(string $key): ReportDefinition
    {
        return $this->reports[$key]
            ?? throw new InvalidArgumentException("Unknown report key: {$key}");
    }
}
