<?php

namespace App\Http\Controllers\Api\V1\Content;

use App\Http\Controllers\Controller;
use App\Http\Resources\FaqResource;
use App\Models\Faq;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use OpenApi\Attributes as OA;

class FaqController extends Controller
{
    #[OA\Get(
        path: '/v1/faqs',
        summary: 'List published FAQs',
        tags: ['FAQs'],
        parameters: [
            new OA\Parameter(
                name: 'category',
                in: 'query',
                required: false,
                schema: new OA\Schema(
                    type: 'string',
                    enum: ['account', 'courses', 'technical', 'other']
                ),
            ),
            new OA\Parameter(
                name: 'q',
                in: 'query',
                required: false,
                description: 'Search FAQs by question in supported languages',
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'per_page',
                in: 'query',
                required: false,
                schema: new OA\Schema(type: 'integer', minimum: 1, maximum: 100),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Published FAQs in requested language',
            ),
        ],
    )]
    public function index(Request $request): AnonymousResourceCollection
    {
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        $faqs = Faq::query()
            ->where('is_published', true)
            ->when(
                $request->filled('category'),
                fn (Builder $query) => $query->where('category', $request->input('category'))
            )
            ->when(
                $request->filled('q'),
                function (Builder $query) use ($request) {
                    $search = $request->input('q');

                    $query->where(function (Builder $query) use ($search) {
                        foreach (['ar', 'en', 'de'] as $locale) {
                            $query->orWhere(
                                "question->{$locale}",
                                'like',
                                "%{$search}%"
                            );
                        }
                    });
                }
            )
            ->orderBy('position')
            ->paginate($perPage);

        return FaqResource::collection($faqs);
    }

    #[OA\Get(
        path: '/v1/faqs/{faq}',
        summary: 'Show a published FAQ',
        tags: ['FAQs'],
        parameters: [
            new OA\Parameter(
                name: 'faq',
                in: 'path',
                required: true,
                schema: new OA\Schema(type: 'string', format: 'uuid'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Published FAQ in requested language',
            ),
            new OA\Response(
                response: 404,
                description: 'FAQ not found or not published',
            ),
        ],
    )]
    public function show(string $faq): FaqResource
    {
        $faq = Faq::query()
            ->where('uuid', $faq)
            ->where('is_published', true)
            ->firstOrFail();

        return FaqResource::make($faq);
    }
}
