<?php

namespace App\Http\Controllers\Api\V1\Content;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;

/**
 * ONB-07: public platform contact info (site footer and "Contact us" page).
 * Values come from config/contact.php; address and working hours are translated.
 */
class ContactInfoController extends Controller
{
    #[OA\Get(
        path: '/v1/contact-info',
        operationId: 'contactInfo',
        summary: 'Platform contact information',
        description: 'Public endpoint. Address and working hours follow the Accept-Language header (ar, en, de). '
            .'Social links that are not configured are left out.',
        tags: ['Contact Info'],
        parameters: [
            new OA\Parameter(
                name: 'Accept-Language',
                in: 'header',
                required: false,
                schema: new OA\Schema(type: 'string', enum: ['ar', 'en', 'de'], example: 'en')
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Contact information in the requested language',
                content: new OA\JsonContent(
                    required: ['data'],
                    properties: [
                        new OA\Property(
                            property: 'data',
                            type: 'object',
                            properties: [
                                new OA\Property(property: 'email', type: 'string', example: 'support@example.com'),
                                new OA\Property(property: 'phone', type: 'string', example: '+963000000000'),
                                new OA\Property(property: 'address', type: 'string', example: 'Damascus, Syria'),
                                new OA\Property(property: 'working_hours', type: 'string', example: 'Sunday - Thursday: 9:00 - 17:00'),
                                new OA\Property(
                                    property: 'social',
                                    type: 'object',
                                    properties: [
                                        new OA\Property(property: 'facebook', type: 'string', example: 'https://facebook.com/solaris-example'),
                                        new OA\Property(property: 'linkedin', type: 'string', example: 'https://linkedin.com/company/solaris-example'),
                                        new OA\Property(property: 'instagram', type: 'string', example: 'https://instagram.com/solaris-example'),
                                        new OA\Property(property: 'youtube', type: 'string', example: 'https://youtube.com/@solaris-example'),
                                    ]
                                ),
                            ]
                        ),
                    ]
                )
            ),
        ],
    )]
    public function __invoke(Request $request): JsonResponse
    {
        $locale = $request->getPreferredLanguage(['ar', 'en', 'de'])
            ?? config('app.fallback_locale', 'en');

        // Drop empty links. Cast keeps "social" a JSON object even when it is empty.
        $social = (object) array_filter(config('contact.social'));

        return response()->json([
            'data' => [
                'email' => config('contact.support_email'),
                'phone' => config('contact.phone'),
                'address' => __('contact.address', [], $locale),
                'working_hours' => __('contact.working_hours', [], $locale),
                'social' => $social,
            ],
        ]);
    }
}
