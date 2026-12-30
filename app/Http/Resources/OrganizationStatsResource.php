<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrganizationStatsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'cards' => array_map(
                static fn (array $card): array => [
                    'key' => $card['key'],
                    'value' => $card['value'],
                    'label' => $card['label'],
                ],
                $this->resource['cards'],
            ),
            'generated_at' => $this->resource['generated_at'],
        ];
    }
}
