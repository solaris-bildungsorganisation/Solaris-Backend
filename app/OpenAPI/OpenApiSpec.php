<?php

namespace App\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: 'wave1-1.0.0',
    title: 'Solaris Backend API'
)]
#[OA\Server(
    url: '/api',
    description: 'Local Development Server'
)]
#[OA\Server(
    url: 'https://example.com',
    description: 'Staging Server'
)]

#[OA\SecurityScheme(
    securityScheme: 'bearerAuth',
    type: 'http',
    scheme: 'bearer',
    bearerFormat: 'Sanctum Personal Access Token'
)]
#[OA\Components(
    parameters: [
        new OA\Parameter(
            parameter: 'AcceptLanguage',
            name: 'Accept-Language',
            in: 'header',
            required: false,
            description: 'Preferred response language (ar, en, de)',
            schema: new OA\Schema(
                type: 'string',
                default: 'ar',
                enum: ['ar', 'en', 'de']
            )
        ),
    ],
    schemas: [
        new OA\Schema(
            schema: 'Error',
            type: 'object',
            required: ['message'],
            properties: [
                new OA\Property(
                    property: 'message',
                    type: 'string',
                    example: 'Unauthenticated.'
                ),
                new OA\Property(
                    property: 'code',
                    type: 'string',
                    nullable: true,
                    example: 'MFA_VERIFICATION_REQUIRED',
                    description: 'Optional machine-readable error code when applicable'
                ),
            ]
        ),
        new OA\Schema(
            schema: 'ValidationError',
            type: 'object',
            required: ['message', 'errors'],
            properties: [
                new OA\Property(
                    property: 'message',
                    type: 'string',
                    example: 'The given data was invalid.'
                ),
                new OA\Property(
                    property: 'errors',
                    type: 'object',
                    additionalProperties: new OA\AdditionalProperties(
                        type: 'array',
                        items: new OA\Items(type: 'string')
                    ),
                    example: [
                        'email' => ['The email field is required.'],
                        'password' => ['The password field must be at least 8 characters.'],
                    ]
                ),
            ]
        ),
        new OA\Schema(
            schema: 'PaginationMeta',
            type: 'object',
            properties: [
                new OA\Property(property: 'current_page', type: 'integer', example: 1),
                new OA\Property(property: 'from', type: 'integer', nullable: true, example: 1),
                new OA\Property(property: 'last_page', type: 'integer', example: 5),
                new OA\Property(property: 'path', type: 'string', example: 'http://localhost/api/v1/organizations'),
                new OA\Property(property: 'per_page', type: 'integer', example: 15),
                new OA\Property(property: 'to', type: 'integer', nullable: true, example: 15),
                new OA\Property(property: 'total', type: 'integer', example: 72),
            ]
        ),
    ],
    responses: [
        new OA\Response(
            response: 'Unauthorized',
            description: 'Unauthenticated - Missing or invalid token (401)',
            content: new OA\JsonContent(
                ref: '#/components/schemas/Error',
                example: ['message' => 'Unauthenticated.']
            )
        ),
        new OA\Response(
            response: 'Forbidden',
            description: 'Forbidden - Insufficient permissions (403)',
            content: new OA\JsonContent(
                ref: '#/components/schemas/Error',
                example: ['message' => 'This action is unauthorized.']
            )
        ),
        new OA\Response(
            response: 'NotFound',
            description: 'Resource not found (404)',
            content: new OA\JsonContent(
                ref: '#/components/schemas/Error',
                example: ['message' => 'Resource not found.']
            )
        ),
        new OA\Response(
            response: 'ValidationError',
            description: 'Validation failed (422)',
            content: new OA\JsonContent(
                ref: '#/components/schemas/ValidationError'
            )
        ),
        new OA\Response(
            response: 'TooManyRequests',
            description: 'Too many requests - Rate limit exceeded (429)',
            content: new OA\JsonContent(
                ref: '#/components/schemas/Error',
                example: ['message' => 'Too Many Attempts.']
            )
        ),
    ]
)]
#[OA\OpenApi(openapi: '3.1.0')]
final class OpenApiSpec {}
