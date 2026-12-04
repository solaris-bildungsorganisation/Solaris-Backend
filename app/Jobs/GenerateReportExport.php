<?php

namespace App\Jobs;

use App\Models\ReportExport;
use App\ReportExportStatus;
use App\Reports\ReportRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Throwable;

class GenerateReportExport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public ReportExport $export)
    {
        $this->onQueue('reports');
    }

    public function handle(ReportRegistry $registry): void
    {
        $export = $this->export;
        $export->forceFill(['status' => ReportExportStatus::Processing->value])->save();

        $exporter = $export->user;
        $report = $registry->get($export->report_key);
        $path = 'report-exports/'.$export->uuid.'.'.$export->format;

        Storage::disk('local')->makeDirectory('report-exports');
        $fullPath = Storage::disk('local')->path($path);

        $writer = $export->format === 'csv' ? new CsvWriter : new XlsxWriter;
        $writer->openToFile($fullPath);
        $writer->addRow(Row::fromValues(
            $report->headings($exporter->preferred_language ?? 'ar')
        ));

        $count = 0;

        // visibleTo يتطبّق مرة ثانية عند التنفيذ (داخل query)
        $report->query($exporter, $export->filters ?? [])
            ->chunkById(500, function ($rows) use ($writer, $report, &$count) {
                foreach ($rows as $model) {
                    $writer->addRow(Row::fromValues($report->row($model)));
                    $count++;
                }
            });

        $writer->close();

        $export->forceFill([
            'status' => ReportExportStatus::Completed->value,
            'file_path' => $path,
            'row_count' => $count,
            'completed_at' => now(),
            'expires_at' => now()->addHours(24),
        ])->save();
    }

    public function failed(Throwable $e): void
    {
        $this->export->forceFill([
            'status' => ReportExportStatus::Failed->value,
            'error' => class_basename($e),
        ])->save();
    }
}
