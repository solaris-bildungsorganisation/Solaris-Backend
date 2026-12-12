<?php

namespace App\Http\Resources\Security;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use OpenApi\Attributes as OA;

/**
 * SEC-06 — حساب مقفل (أو نتيجة فك القفل). بلا بريد/هاتف: المعرّف العام uuid فقط.
 *
 * @mixin User
 */
#[OA\Schema(
    schema: 'LockedAccount',
    type: 'object',
    properties: [
        new OA\Property(property: 'uuid', type: 'string', format: 'uuid'),
        new OA\Property(property: 'display_name', type: 'string'),
        new OA\Property(property: 'status', type: 'string', example: 'active'),
        new OA\Property(property: 'failed_login_count', type: 'integer', example: 5),
        new OA\Property(property: 'locked_until', type: 'string', format: 'date-time', nullable: true),
        new OA\Property(property: 'last_login_at', type: 'string', format: 'date-time', nullable: true),
    ]
)]
class LockedAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'display_name' => $this->display_name,
            'status' => $this->status,
            'failed_login_count' => (int) $this->failed_login_count,
            'locked_until' => $this->locked_until?->toIso8601String(),
            'last_login_at' => $this->last_login_at?->toIso8601String(),
        ];
    }
}
