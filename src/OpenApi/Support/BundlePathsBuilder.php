<?php

declare(strict_types=1);

namespace PhrameCms\Api\OpenApi\Support;

use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Entity\Model\EntityQuery;
use PhrameCms\Entity\Workflow\WorkflowState;

/**
 * Internal builder for dynamic per-bundle OpenAPI 3.1.0 content path items.
 *
 * @internal
 */
final readonly class BundlePathsBuilder
{
    /**
     * @return array<string, array<string, mixed>>
     */
    public static function build(
        string $entityType,
        string $bundle,
        string $resourceType,
        string $fieldsSchemaName,
        string $documentSchemaName,
        string $collectionSchemaName,
    ): array {
        $collectionPath = sprintf('/api/v1/content/%s/%s', $entityType, $bundle);
        $itemPath = $collectionPath . '/{id}';
        $revisionsPath = $itemPath . '/revisions';
        $transitionsPath = $itemPath . '/transitions';

        $idPathParam = [
            'name' => 'id',
            'in' => 'path',
            'required' => true,
            'schema' => ['type' => 'string'],
        ];

        $createRequestBody = OpenApiComponentsBuilder::dualJsonRequestBody([
            'oneOf' => [
                [
                    'type' => 'object',
                    'required' => ['data'],
                    'properties' => [
                        'data' => [
                            'type' => 'object',
                            'required' => ['attributes'],
                            'properties' => [
                                'type' => ['type' => 'string', 'const' => $resourceType],
                                'id' => ['type' => 'string'],
                                'attributes' => ['$ref' => '#/components/schemas/' . $fieldsSchemaName],
                                'relationships' => ['type' => 'object', 'additionalProperties' => true],
                            ],
                        ],
                        'state' => ['type' => 'string', 'enum' => WorkflowState::values()],
                        'meta' => ['type' => 'object', 'additionalProperties' => true],
                    ],
                ],
                [
                    'type' => 'object',
                    'required' => ['fields'],
                    'properties' => [
                        'id' => ['type' => 'string'],
                        'fields' => ['$ref' => '#/components/schemas/' . $fieldsSchemaName],
                        'state' => ['type' => 'string', 'enum' => WorkflowState::values()],
                        'log_message' => ['type' => 'string'],
                    ],
                ],
            ],
        ]);

        $updateRequestBody = OpenApiComponentsBuilder::dualJsonRequestBody([
            'oneOf' => [
                [
                    'type' => 'object',
                    'required' => ['data'],
                    'properties' => [
                        'data' => [
                            'type' => 'object',
                            'properties' => [
                                'type' => ['type' => 'string', 'const' => $resourceType],
                                'id' => ['type' => 'string'],
                                'attributes' => ['type' => 'object', 'additionalProperties' => true],
                                'relationships' => ['type' => 'object', 'additionalProperties' => true],
                            ],
                        ],
                        'meta' => ['type' => 'object', 'additionalProperties' => true],
                    ],
                ],
                [
                    'type' => 'object',
                    'required' => ['fields'],
                    'properties' => [
                        'fields' => ['type' => 'object', 'additionalProperties' => true],
                        'log_message' => ['type' => 'string'],
                    ],
                ],
            ],
        ]);

        return [
            $collectionPath => [
                'get' => [
                    'operationId' => sprintf('content.%s.%s.list', $entityType, $bundle),
                    'summary' => sprintf('List %s (%s) entities', $bundle, $entityType),
                    'tags' => ['Content'],
                    'security' => [
                        ['bearerAuth' => []],
                        [],
                    ],
                    'parameters' => [
                        OpenApiComponentsBuilder::deepObjectQueryParam(
                            'filter',
                            'Field filter conditions (combined with AND); supports bounded filter[any_of][0..9][field] OR filter groups (1 level deep)',
                            properties: [
                                'any_of' => [
                                    'type' => 'array',
                                    'minItems' => 1,
                                    'maxItems' => EntityQuery::MAX_ANY_OF_BRANCHES,
                                    'description' => 'Optional list of 1-10 non-empty filter maps combined with logical OR (fields within each branch combine with logical AND; the group is AND-ed with top-level filters; 1 level deep)',
                                    'items' => [
                                        'type' => 'object',
                                        'minProperties' => 1,
                                        'additionalProperties' => true,
                                    ],
                                ],
                            ],
                        ),
                        OpenApiComponentsBuilder::queryParam('sort', ['type' => 'string'], 'Comma-separated sort fields (prefix with "-" for descending)'),
                        OpenApiComponentsBuilder::queryParam('page[limit]', ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryParser::DEFAULT_MAX_LIMIT], 'Page size'),
                        OpenApiComponentsBuilder::queryParam('page[offset]', ['type' => 'integer', 'minimum' => 0], 'Page offset'),
                        OpenApiComponentsBuilder::deepObjectQueryParam('fields', 'Sparse fieldset selection keyed by resource type or bundle', ['type' => 'string']),
                        OpenApiComponentsBuilder::queryParam('include', ['type' => 'string'], 'Comma-separated relationship names to include'),
                        OpenApiComponentsBuilder::ifNoneMatchHeaderParam(),
                    ],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::cacheableJsonApiResponse('Paginated entity collection', $collectionSchemaName),
                        '304' => OpenApiComponentsBuilder::notModifiedResponse(),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Invalid query parameters'),
                    ],
                ],
                'post' => [
                    'operationId' => sprintf('content.%s.%s.create', $entityType, $bundle),
                    'summary' => sprintf('Create a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        OpenApiComponentsBuilder::dryRunParam(),
                        OpenApiComponentsBuilder::idempotencyHeaderParam(),
                    ],
                    'requestBody' => $createRequestBody,
                    'responses' => [
                        '201' => OpenApiComponentsBuilder::jsonApiResponse('Created entity', $documentSchemaName),
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Dry-run preview without persistence', $documentSchemaName),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '409' => OpenApiComponentsBuilder::problemResponse('Entity already exists'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Validation error'),
                    ],
                ],
            ],
            $itemPath => [
                'parameters' => [$idPathParam],
                'get' => [
                    'operationId' => sprintf('content.%s.%s.get', $entityType, $bundle),
                    'summary' => sprintf('Get a %s (%s) entity by ID', $bundle, $entityType),
                    'tags' => ['Content'],
                    'security' => [
                        ['bearerAuth' => []],
                        [],
                    ],
                    'parameters' => [
                        OpenApiComponentsBuilder::deepObjectQueryParam('fields', 'Sparse fieldset selection keyed by resource type or bundle', ['type' => 'string']),
                        OpenApiComponentsBuilder::queryParam('include', ['type' => 'string'], 'Comma-separated relationship names to include'),
                        OpenApiComponentsBuilder::ifNoneMatchHeaderParam(),
                    ],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::cacheableJsonApiResponse('Entity resource', $documentSchemaName),
                        '304' => OpenApiComponentsBuilder::notModifiedResponse(),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Entity not found'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Invalid query parameters'),
                    ],
                ],
                'patch' => [
                    'operationId' => sprintf('content.%s.%s.update', $entityType, $bundle),
                    'summary' => sprintf('Update a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        OpenApiComponentsBuilder::dryRunParam(),
                        OpenApiComponentsBuilder::idempotencyHeaderParam(),
                    ],
                    'requestBody' => $updateRequestBody,
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Updated entity (or dry-run preview)', $documentSchemaName),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Entity not found'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Validation error'),
                    ],
                ],
                'delete' => [
                    'operationId' => sprintf('content.%s.%s.delete', $entityType, $bundle),
                    'summary' => sprintf('Delete a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        OpenApiComponentsBuilder::dryRunParam(),
                        OpenApiComponentsBuilder::idempotencyHeaderParam(),
                    ],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Deletion confirmation (or dry-run preview)', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Entity not found'),
                        '409' => OpenApiComponentsBuilder::problemResponse('Entity is still referenced by another entity'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Invalid query parameters'),
                    ],
                ],
            ],
            $revisionsPath => [
                'parameters' => [$idPathParam],
                'get' => [
                    'operationId' => sprintf('content.%s.%s.revisions', $entityType, $bundle),
                    'summary' => sprintf('List revisions for a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Revision history', 'JsonApiDocument'),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Entity not found'),
                    ],
                ],
            ],
            $transitionsPath => [
                'parameters' => [$idPathParam],
                'post' => [
                    'operationId' => sprintf('content.%s.%s.transition', $entityType, $bundle),
                    'summary' => sprintf('Transition workflow state for a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        OpenApiComponentsBuilder::dryRunParam(),
                        OpenApiComponentsBuilder::idempotencyHeaderParam(),
                    ],
                    'requestBody' => OpenApiComponentsBuilder::dualJsonRequestBody([
                        'oneOf' => [
                            [
                                'type' => 'object',
                                'required' => ['data'],
                                'properties' => [
                                    'data' => [
                                        'type' => 'object',
                                        'required' => ['attributes'],
                                        'properties' => [
                                            'attributes' => [
                                                'type' => 'object',
                                                'required' => ['state'],
                                                'properties' => [
                                                    'state' => ['type' => 'string', 'enum' => WorkflowState::values()],
                                                    'log_message' => ['type' => 'string'],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            [
                                'type' => 'object',
                                'required' => ['state'],
                                'properties' => [
                                    'state' => ['type' => 'string', 'enum' => WorkflowState::values()],
                                    'log_message' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ]),
                    'responses' => [
                        '200' => OpenApiComponentsBuilder::jsonApiResponse('Transitioned entity (or dry-run preview)', $documentSchemaName),
                        '401' => OpenApiComponentsBuilder::problemResponse('Authentication required'),
                        '403' => OpenApiComponentsBuilder::problemResponse('Insufficient permissions'),
                        '404' => OpenApiComponentsBuilder::problemResponse('Entity not found'),
                        '422' => OpenApiComponentsBuilder::problemResponse('Invalid transition or validation error'),
                    ],
                ],
            ],
        ];
    }
}
