<?php

namespace App\Http\Resources\Security;

use App\Models\AuthEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * SEC-06 — حدث مصادقة للعرض الإداري. لا يُعرض المعرّف الداخلي ولا بريد/هاتف المستخدم؛
 * identifier_hash يُعرض كما هو (HMAC، لا يمكن عكسه إلى المعرّف الخام).
 *
 * @mixin AuthEvent
 */
class AuthEventResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'event' => $this->event,
            'user' => $this->user ? [
                'uuid' => $this->user->uuid,
                'display_name' => $this->user->display_name,
            ] : null,
            'identifier_hash' => $this->identifier_hash,
            'ip_address' => $this->ip_address,
            'user_agent' => $this->user_agent,
            'metadata' => $this->metadata ?? (object) [],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
