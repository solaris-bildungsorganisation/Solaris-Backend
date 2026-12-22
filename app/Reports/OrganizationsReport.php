<?php

namespace App\Reports;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class OrganizationsReport implements ReportDefinition
{
    public function key(): string
    {
        return 'organizations';
    }

    public function headings(string $locale): array
    {
        return $locale === 'ar'
            ? ['المعرّف', 'الاسم', 'النوع', 'الحالة', 'الدولة', 'المنطقة', 'تاريخ الإنشاء']
            : ['ID', 'Name', 'Type', 'Status', 'Country', 'Region', 'Created at'];
    }

    public function query(User $exporter, array $filters): Builder
    {
        $query = Organization::query()->visibleTo($exporter, 'reports.export');

        if (! empty($filters['country_id'])) {
            $query->where('country_id', $filters['country_id']);
        }

        if (! empty($filters['region_id'])) {
            $query->where('region_id', $filters['region_id']);
        }

        return $query->orderBy('id');
    }

    public function row(Model $model): array
    {
        return [
            $model->uuid,
            $model->name,
            $model->type?->value ?? $model->type,
            $model->status?->value ?? $model->status,
            $model->country_id,
            $model->region_id,
            $model->created_at?->toDateTimeString(),
        ];
    }
}
