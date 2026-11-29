<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountTypeRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'status' => $this->status,
            'purpose' => $this->purpose,
            'attachments' => $this->attachments ?? [],
            'requested_role' => [
                'id' => $this->requestedRole?->getKey(),
                'name' => $this->requestedRole?->name,
                'display_name' => $this->requestedRole?->getTranslations('display_name'),
                'context_id' => $this->requestedRole?->context_id,
                'allowed_scope_types' => $this->requestedRole?->allowed_scope_types,
            ],
            'applicant' => [
                'uuid' => $this->user?->uuid,
                'display_name' => $this->user?->display_name,
                'email' => $this->user?->email,
                'phone' => $this->user?->phone,
                'country_id' => $this->user?->country_id,
                'region_id' => $this->user?->region_id,
            ],
            'organization' => $this->organization ? [
                'id' => $this->organization->getKey(),
                'name' => $this->organization->name,
            ] : null,
            'region' => $this->region ? [
                'id' => $this->region->getKey(),
                'name' => $this->region->name,
                'country_id' => $this->region->country_id,
            ] : null,
            'review' => [
                'reviewed_by' => $this->reviewed_by,
                'reviewer_name' => $this->reviewer?->display_name,
                'reviewed_at' => $this->reviewed_at?->toISOString(),
                'review_note' => $this->review_note,
                'granted_scope_id' => $this->granted_scope_id,
            ],
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
