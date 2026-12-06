<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MetricSnapshotResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'metric_key' => $this['metric_key'],
            'period_type' => $this['period_type'],
            'aggregation' => $this['aggregation'],
            'scope' => $this['scope'],
            'dimensions' => $this['dimensions'],
            'series' => $this['series'],
        ];
    }
}
