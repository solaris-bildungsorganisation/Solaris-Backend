<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\LookupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LookupController extends Controller
{
    public function __construct(private readonly LookupService $service) {}

    public function index(Request $request): JsonResponse
    {
        $locale = $this->extractLocale($request->header('Accept-Language'));
        $only   = $this->parseOnly($request->query('only'));

        return response()->json([
            'data' => $this->service->getLookups($locale, $only),
        ]);
    }

    private function extractLocale(?string $header): string
    {
        $header  = strtolower((string) $header);
        $primary = explode(',', $header)[0] ?? '';
        $primary = explode(';', $primary)[0];
        $primary = explode('-', trim($primary))[0];

        return $primary !== '' ? $primary : 'ar';
    }

    private function parseOnly(?string $raw): ?array
    {
        if (!$raw) {
            return null;
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw))));
    }
}
