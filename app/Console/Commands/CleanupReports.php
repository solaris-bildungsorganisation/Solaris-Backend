<?php

namespace App\Console\Commands;

use App\Models\ReportExport;
use App\ReportExportStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class CleanupReports extends Command
{
    protected $signature = 'cleanup:reports';

    protected $description = 'Delete expired report export files and mark them as expired';

    public function handle(): int
    {
        $count = 0;

        ReportExport::query()
            ->where('status', ReportExportStatus::Completed->value)
            ->where('expires_at', '<=', now())
            ->each(function (ReportExport $export) use (&$count) {
                if ($export->file_path) {
                    Storage::disk('local')->delete($export->file_path);
                }

                $export->forceFill([
                    'status' => ReportExportStatus::Expired->value,
                    'file_path' => null,
                ])->save();

                $count++;
            });

        $this->info("Expired {$count} report export(s).");

        return self::SUCCESS;
    }
}
