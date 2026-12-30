<?php

namespace App\Http\Controllers\Api\V1\Meta;

use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Services\GeoReferenceCache;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use OpenApi\Attributes as OA;

class CountryController extends Controller
{
    #[OA\Get(
        path: '/v1/meta/countries',
        operationId: 'metaCountriesIndex',
        tags: ['Meta'],
        summary: 'الدول النشطة',
        description: 'يعرض الدول النشطة مع بحث بالاسم أو رمز الدولة وترقيم موحد.',
        parameters: [
            new OA\Parameter(
                name: 'q',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', maxLength: 100, example: 'SY')
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 15)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'قائمة الدول النشطة مع بيانات الترقيم',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object')),
                        new OA\Property(property: 'links', type: 'object'),
                        new OA\Property(
                            property: 'meta',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'current_page', type: 'integer', example: 1),
                                new OA\Property(property: 'last_page', type: 'integer', example: 4),
                                new OA\Property(property: 'per_page', type: 'integer', example: 15),
                                new OA\Property(property: 'total', type: 'integer', example: 52),
                            ]
                        ),
                    ],
                    example: [
                        'data' => [
                            ['id' => 1, 'iso2' => 'SY', 'iso3' => 'SYR', 'name' => 'سوريا'],
                        ],
                        'links' => [
                            'first' => 'https://example.test/api/v1/meta/countries?page=1',
                            'last' => 'https://example.test/api/v1/meta/countries?page=4',
                            'prev' => null,
                            'next' => 'https://example.test/api/v1/meta/countries?page=2',
                        ],
                        'meta' => [
                            'current_page' => 1,
                            'last_page' => 4,
                            'per_page' => 15,
                            'total' => 52,
                        ],
                    ]
                )
            ),
            new OA\Response(response: 422, description: 'قيمة بحث أو ترقيم صفحات غير صالحة'),
        ]
    )]
    public function index(Request $request, GeoReferenceCache $cache): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $items = collect($cache->countries($request->getLocale()));

        if (! empty($filters['q'])) {
            $term = $filters['q'];

            $items = $items->filter(
                fn (array $country): bool => $this->matchesSearch($country, $term)
            );
        }

        return $this->paginate(
            $items->values(),
            $request,
            (int) ($filters['per_page'] ?? 15)
        );
    }

    #[OA\Get(
        path: '/v1/meta/countries/{country}/regions',
        operationId: 'metaCountryRegions',
        tags: ['Meta'],
        summary: 'المناطق النشطة التابعة لدولة',
        description: 'يعرض المناطق النشطة التابعة للدولة مع فلاتر اختيارية وترقيم موحد.',
        parameters: [
            new OA\Parameter(
                name: 'country',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'integer', example: 1)
            ),
            new OA\Parameter(
                name: 'q',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'string', maxLength: 100, example: 'دمشق')
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['governorate', 'district', 'city', 'state']
                )
            ),
            new OA\Parameter(
                name: 'parent_id',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', nullable: true, example: 3)
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100, default: 15)
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'قائمة المناطق النشطة مع بيانات الترقيم',
                content: new OA\JsonContent(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'data', type: 'array', items: new OA\Items(type: 'object')),
                        new OA\Property(property: 'links', type: 'object'),
                        new OA\Property(
                            property: 'meta',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'current_page', type: 'integer', example: 1),
                                new OA\Property(property: 'last_page', type: 'integer', example: 2),
                                new OA\Property(property: 'per_page', type: 'integer', example: 15),
                                new OA\Property(property: 'total', type: 'integer', example: 23),
                            ]
                        ),
                    ],
                    example: [
                        'data' => [
                            ['id' => 3, 'country_id' => 1, 'parent_id' => null, 'type' => 'governorate', 'code' => 'DAM', 'name' => 'دمشق'],
                        ],
                        'links' => [
                            'first' => 'https://example.test/api/v1/meta/countries/1/regions?page=1',
                            'last' => 'https://example.test/api/v1/meta/countries/1/regions?page=2',
                            'prev' => null,
                            'next' => 'https://example.test/api/v1/meta/countries/1/regions?page=2',
                        ],
                        'meta' => [
                            'current_page' => 1,
                            'last_page' => 2,
                            'per_page' => 15,
                            'total' => 23,
                        ],
                    ]
                )
            ),
            new OA\Response(response: 404, description: 'الدولة غير موجودة أو غير نشطة'),
            new OA\Response(response: 422, description: 'قيمة فلتر أو ترقيم صفحات غير صالحة'),
        ]
    )]
    public function regions(
        Request $request,
        Country $country,
        GeoReferenceCache $cache
    ): AnonymousResourceCollection {
        abort_unless($country->is_active, 404);

        $filters = $request->validate([
            'q' => ['sometimes', 'string', 'max:100'],
            'type' => [
                'sometimes',
                Rule::in(['governorate', 'district', 'city', 'state']),
            ],
            'parent_id' => ['sometimes', 'nullable', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $items = collect($cache->regions($country, $request->getLocale()));

        if (isset($filters['type'])) {
            $items = $items->where('type', $filters['type']);
        }

        if (array_key_exists('parent_id', $filters)) {
            $parentId = $filters['parent_id'];

            $items = $items->filter(
                fn (array $region): bool => $parentId === null
                    ? $region['parent_id'] === null
                    : (int) $region['parent_id'] === (int) $parentId
            );
        }

        if (! empty($filters['q'])) {
            $term = $filters['q'];

            $items = $items->filter(
                fn (array $region): bool => $this->matchesSearch($region, $term)
            );
        }

        return $this->paginate(
            $items->values(),
            $request,
            (int) ($filters['per_page'] ?? 15)
        );
    }

    private function matchesSearch(array $item, string $term): bool
    {
        $searchable = [
            $item['name'] ?? null,
            $item['iso2'] ?? null,
            $item['iso3'] ?? null,
            $item['code'] ?? null,
            ...array_values($item['translations'] ?? []),
        ];

        foreach ($searchable as $value) {
            if (is_string($value) && mb_stripos($value, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    private function paginate(
        Collection $items,
        Request $request,
        int $perPage
    ): AnonymousResourceCollection {
        $page = LengthAwarePaginator::resolveCurrentPage();

        $paginator = new LengthAwarePaginator(
            $items->forPage($page, $perPage)->values(),
            $items->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        return JsonResource::collection($paginator);
    }
}
