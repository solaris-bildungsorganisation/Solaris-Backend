<?php

namespace App\Reports;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

interface ReportDefinition
{
    public function key(): string;

    /** @return list<string> عناوين الأعمدة بلغة المُصدِّر */
    public function headings(string $locale): array;

    /** الاستعلام مقيّد بنطاق المُصدِّر عبر visibleTo */
    public function query(User $exporter, array $filters): Builder;

    /** @return list<scalar|null> صف واحد بنفس ترتيب العناوين */
    public function row(Model $model): array;
}
