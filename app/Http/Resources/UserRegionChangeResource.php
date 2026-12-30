<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserRegionChangeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'old_country_id' => $this->old_country_id,
            'old_region_id' => $this->old_region_id,
            'new_country_id' => $this->new_country_id,
            'new_region_id' => $this->new_region_id,
            'old_country' => $this->whenLoaded('oldCountry', fn () => $this->oldCountry ? [
                'id' => $this->oldCountry->id,
                'name' => $this->oldCountry->getTranslation('name', $request->getLocale()),
            ] : null),
            'old_region' => $this->whenLoaded('oldRegion', fn () => $this->oldRegion ? [
                'id' => $this->oldRegion->id,
                'name' => $this->oldRegion->getTranslation('name', $request->getLocale()),
            ] : null),
            'new_country' => $this->whenLoaded('newCountry', fn () => $this->newCountry ? [
                'id' => $this->newCountry->id,
                'name' => $this->newCountry->getTranslation('name', $request->getLocale()),
            ] : null),
            'new_region' => $this->whenLoaded('newRegion', fn () => $this->newRegion ? [
                'id' => $this->newRegion->id,
                'name' => $this->newRegion->getTranslation('name', $request->getLocale()),
            ] : null),
            'reason' => $this->reason,
            'status' => $this->status,
            'created_at' => $this->created_at,
            'reviewed_at' => $this->reviewed_at,
        ];
    }
}
