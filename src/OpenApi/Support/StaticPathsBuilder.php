<?php

declare(strict_types=1);

namespace PhrameCms\Api\OpenApi\Support;

use PhrameCms\Api\Http\Support\ApiResponder;

/**
 * Internal builder for static OpenAPI 3.1.0 path items (config, schema, and OpenAPI endpoints).
 *
 * @internal
 */
final readonly class StaticPathsBuilder
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function build(bool $publicOpenApi): array
    {
        $openApiOperation = [
            'operationId' => 'openapi.spec',
            'summary' => 'Get live OpenAPI 3.1.0 specification',
            'tags' => ['OpenAPI'],
            'responses' => [
                '200' => [
                    'description' => 'OpenAPI 3.1.0 JSON specification',
                    'content' => [
                        ApiResponder::JSON_CONTENT_TYPE => [
                            'schema' => [
                                'type' => 'object',
                                'additionalProperties' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        if ($publicOpenApi) {
            $openApiOperation['security'] = [];
        } else {
            $openApiOperation['responses']['401'] = OpenApiComponentsBuilder::problemResponse('Authentication required');
        }

        return [
            '/api/v1/config' => [
                'get' => [
                    'operationId' => 'config.list',
                    'summary' => 'List configuration names',
                    'tags' => ['Config'],
                    'parameters' => [
                        OpenApiComponentsBuilder::queryParam('prefix', ['type' => 'string'], 'Filter configuration names by prefix'),
                    ],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Configuration names', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Invalid query parameters'),
                    ],
                ],
            ],
            '/api/v1/config/diff' => [
                'get' => [
                    'operationId' => 'config.diff',
                    'summary' => 'Diff active configuration against sync storage or snapshot',
                    'tags' => ['Config'],
                    'parameters' => [
                        OpenApiComponentsBuilder::queryParam('prefix', ['type' => 'string'], 'Configuration name prefix'),
                        OpenApiComponentsBuilder::queryParam('snapshot_id', ['type' => 'string'], 'Snapshot ID to diff against'),
                    ],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Configuration diff', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Snapshot not found'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Invalid diff parameters'),
                    ],
                ],
            ],
            '/api/v1/config/{name}' => [
                'parameters' => [
                    [
                        'name' => 'name',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'get' => [
                    'operationId' => 'config.get',
                    'summary' => 'Get a configuration object',
                    'tags' => ['Config'],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Configuration object', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Configuration not found'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Invalid configuration name'),
                    ],
                ],
                'put' => [
                    'operationId' => 'config.set',
                    'summary' => 'Create or update a configuration object',
                    'tags' => ['Config'],
                    'parameters' => [
                        OpenApiComponentsBuilder::dryRunParam(),
                        OpenApiComponentsBuilder::idempotencyHeaderParam(),
                    ],
                    'requestBody' => OpenApiComponentsBuilder::dualJsonRequestBody([
                        'type' => 'object',
                        'additionalProperties' => true,
                    ]),
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Updated configuration (or dry-run preview)', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Validation error'),
                    ],
                ],
                'delete' => [
                    'operationId' => 'config.delete',
                    'summary' => 'Delete a configuration object',
                    'tags' => ['Config'],
                    'parameters' => [
                        OpenApiComponentsBuilder::dryRunParam(),
                        OpenApiComponentsBuilder::queryParam('reason', ['type' => 'string'], 'Audit reason for deletion'),
                        OpenApiComponentsBuilder::idempotencyHeaderParam(),
                    ],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Deletion confirmation (or dry-run preview)', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Configuration not found'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Validation error'),
                    ],
                ],
            ],
            '/api/v1/schema' => [
                'get' => [
                    'operationId' => 'schema.index',
                    'summary' => 'List compiled JSON Schemas for all entity bundles',
                    'tags' => ['Schema'],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Compiled entity bundle schemas', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                    ],
                ],
            ],
            '/api/v1/schema/entities/{entity_type}' => [
                'parameters' => [
                    [
                        'name' => 'entity_type',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'get' => [
                    'operationId' => 'schema.entityType',
                    'summary' => 'List compiled JSON Schemas for an entity type',
                    'tags' => ['Schema'],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Compiled bundle schemas for entity type', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Entity type not found'),
                    ],
                ],
            ],
            '/api/v1/schema/entities/{entity_type}/{bundle}' => [
                'parameters' => [
                    [
                        'name' => 'entity_type',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                    ],
                    [
                        'name' => 'bundle',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'get' => [
                    'operationId' => 'schema.bundle',
                    'summary' => 'Get compiled JSON Schema for a specific entity bundle',
                    'tags' => ['Schema'],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Compiled bundle schema', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Entity type or bundle not found'),
                    ],
                ],
            ],
            '/api/v1/openapi.json' => [
                'get' => $openApiOperation,
            ],
        ];
    }
}
