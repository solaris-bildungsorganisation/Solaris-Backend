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
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ReportExportController extends Controller
{
    #[OA\Get(
        path: '/v1/admin/report-exports',
        summary: 'List my report export requests',
        tags: ['Admin - Report Exports'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AcceptLanguage')],
        responses: [
            new OA\Response(
                response: 200,
                description: 'My export requests',
                content: new OA\JsonContent(example: ['data' => [[
                    'uuid' => '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f',
                    'report_key' => 'users',
                    'format' => 'csv',
                    'status' => 'completed',
                ]]])
            ),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
        ],
    )]

    public function index(Request $request)
    {
        Gate::authorize('viewAny', ReportExport::class);

        $exports = ReportExport::query()
            ->where('user_id', $request->user()->getKey())
            ->latest()
            ->paginate(20);

        return ReportExportResource::collection($exports);
    }
    #[OA\Post(
        path: '/v1/admin/report-exports',
        summary: 'Request a report export (users or organizations) as xlsx or csv',
        tags: ['Admin - Report Exports'],
        security: [['sanctum' => []]],
        parameters: [new OA\Parameter(ref: '#/components/parameters/AcceptLanguage')],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(
            type: 'object',
            required: ['report_key', 'format'],
            example: ['report_key' => 'users', 'format' => 'csv', 'filters' => []],
            properties: [
                new OA\Property(property: 'report_key', type: 'string', enum: ['users', 'organizations']),
                new OA\Property(property: 'format', type: 'string', enum: ['xlsx', 'csv']),
                new OA\Property(property: 'filters', type: 'object'),
            ],
        )),
        responses: [
            new OA\Response(
                response: 202,
                description: 'Export queued',
                content: new OA\JsonContent(example: ['data' => [
                    'uuid' => '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f',
                    'report_key' => 'users',
                    'format' => 'csv',
                    'status' => 'queued',
                ]])
            ),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/Forbidden', response: 403),
            new OA\Response(ref: '#/components/responses/ValidationError', response: 422),
        ],
    )]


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




    #[OA\Get(
        path: '/v1/admin/report-exports/{export}',
        summary: 'Show one of my report export requests',
        tags: ['Admin - Report Exports'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'export', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f'),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Export details',
                content: new OA\JsonContent(example: ['data' => [
                    'uuid' => '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f',
                    'report_key' => 'users',
                    'format' => 'csv',
                    'status' => 'completed',
                ]])
            ),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/NotFound', response: 404),
        ],
    )]


    public function show(Request $request, ReportExport $export)
    {
        $this->ensureOwner($request, $export);
        $this->ensureStillPermitted($request, $export);

        return new ReportExportResource($export);
    }

    #[OA\Get(
        path: '/v1/admin/report-exports/{export}/download',
        summary: 'Download a completed export file (owner only)',
        tags: ['Admin - Report Exports'],
        security: [['sanctum' => []]],
        parameters: [
            new OA\Parameter(ref: '#/components/parameters/AcceptLanguage'),
            new OA\Parameter(name: 'export', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'), example: '9f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f'),
        ],
        responses: [
            new OA\Response(response: 200, description: 'File stream (csv or xlsx)'),
            new OA\Response(ref: '#/components/responses/Unauthorized', response: 401),
            new OA\Response(ref: '#/components/responses/NotFound', response: 404),
        ],
    )]




    public function download(Request $request, ReportExport $export): BinaryFileResponse
    {
        $this->ensureOwner($request, $export);
        $this->ensureStillPermitted($request, $export);

        abort_unless(
            $export->status === ReportExportStatus::Completed->value
                && ! $export->expires_at?->isPast()
                && $export->file_path
                && Storage::disk('local')->exists($export->file_path),
            404
        );

        $this->logExport($request, $export, 'report_export_downloaded');

        return response()->download(
            Storage::disk('local')->path($export->file_path),
            'report-' . $export->report_key . '-' . $export->uuid . '.' . $export->format
        );
    }

    private function ensureOwner(Request $request, ReportExport $export): void
    {
        abort_unless($export->user_id === $request->user()->getKey(), 404);
    }

    /** N-7: الصلاحية المطلوبة لطلب التصدير يجب أن تبقى سارية عند عرضه أو تنزيله. */
    private function ensureStillPermitted(Request $request, ReportExport $export): void
    {
        Gate::forUser($request->user())->authorize('create', [ReportExport::class, $export->report_key]);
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
