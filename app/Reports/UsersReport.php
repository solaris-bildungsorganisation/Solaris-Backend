<?php

namespace App\Reports;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class UsersReport implements ReportDefinition
{
    public function key(): string
    {
        return 'users';
    }

    public function headings(string $locale): array
    {
        return $locale === 'ar'
            ? ['المعرّف', 'الاسم', 'البريد الإلكتروني', 'الحالة', 'الدولة', 'المنطقة', 'تاريخ التسجيل']
            : ['ID', 'Name', 'Email', 'Status', 'Country', 'Region', 'Registered at'];
    }

    public function query(User $exporter, array $filters): Builder
    {
        $query = User::query()->visibleTo($exporter, 'users.export');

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
            $model->email,
            $model->status?->value ?? $model->status,
            $model->country_id,
            $model->region_id,
            $model->created_at?->toDateTimeString(),
        ];
    }
}
