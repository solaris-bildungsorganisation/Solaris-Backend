<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Reports\StoreReportExportRequest;
use App\Http\Resources\ReportExportResource;
use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\ReportExportStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportExportController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('viewAny', ReportExport::class);

        $exports = ReportExport::query()
            ->where('user_id', $request->user()->getKey())
            ->latest()
            ->paginate(20);

        return ReportExportResource::collection($exports);
    }

    public function store(StoreReportExportRequest $request)
    {
        $data = $request->validated();

        Gate::forUser($request->user())->authorize('create', [ReportExport::class, $data['report_key']]);

        $export = ReportExport::create([
            'user_id' => $request->user()->getKey(),
            'report_key' => $data['report_key'],
            'format' => $data['format'],
            'filters' => $data['filters'] ?? [],
        ]);

        GenerateReportExport::dispatch($export);

        $this->logExport($request, $export, 'report_export_requested', [
            'report_key' => $export->report_key,
            'format' => $export->format,
        ]);

        return (new ReportExportResource($export->refresh()))
            ->response()
            ->setStatusCode(202);
    }

    public function show(Request $request, ReportExport $export)
    {
        $this->ensureOwner($request, $export);

        return new ReportExportResource($export);
    }

    public function download(Request $request, ReportExport $export): BinaryFileResponse
    {
        $this->ensureOwner($request, $export);

        abort_unless(
            $export->status === ReportExportStatus::Completed->value
                && $export->file_path
                && Storage::disk('local')->exists($export->file_path),
            404
        );

        $this->logExport($request, $export, 'report_export_downloaded');

        return response()->download(
            Storage::disk('local')->path($export->file_path),
            'report-'.$export->report_key.'-'.$export->uuid.'.'.$export->format
        );
    }

    private function ensureOwner(Request $request, ReportExport $export): void
    {
        abort_unless($export->user_id === $request->user()->getKey(), 404);
    }

    private function logExport(Request $request, ReportExport $export, string $event, array $properties = []): void
    {
        activity('exports')
            ->causedBy($request->user())
            ->performedOn($export)
            ->tap(function ($activity) use ($request) {
                $activity->context_id = null;
                $activity->sensitivity = 'sensitive';
                $activity->ip_address = $request->ip();
                $activity->session_id = null;
            })
            ->withProperties($properties)
            ->log($event);
    }
}
