<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ONB-02 — تحويل حالة النظام إلى شكل الرد الموحد { data: ... }.
 *
 * الـ Resource تحدد الحقول المعروضة صراحة (قائمة بيضاء)،
 * فلا يمكن أن يتسرب أي حقل إضافي أو حساس من طبقة الخدمة إلى الرد.
 */
class SystemStatusResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var array{status: string, checks: array<string, mixed>, application: array<string, string>} $status */
        $status = $this->resource;

        return [
            'status' => $status['status'],
            'checks' => $status['checks'],
            'application' => $status['application'],
        ];
    }
}
