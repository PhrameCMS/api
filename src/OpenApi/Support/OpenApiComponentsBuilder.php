<?php

declare(strict_types=1);

namespace PhrameCms\Api\OpenApi\Support;

use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\Log\LoggerInterface;

/**
 * Internal builder for shared OpenAPI 3.1.0 component schemas, parameters, request bodies, and responses.
 *
 * @internal
 */
final readonly class OpenApiComponentsBuilder
{
    public const string JSON_API_MEDIA_TYPE = ApiResponder::JSON_API_CONTENT_TYPE;
    public const string PROBLEM_MEDIA_TYPE = 'application/problem+json';

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function baseSchemas(): array
    {
        return [
            'ProblemDetails' => [
                'type' => 'object',
                'required' => ['type', 'title', 'status'],
                'properties' => [
                    'type' => ['type' => 'string', 'format' => 'uri-reference'],
                    'title' => ['type' => 'string'],
                    'status' => ['type' => 'integer'],
                    'detail' => ['type' => 'string'],
                    'instance' => ['type' => 'string'],
                    'errors' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'required' => ['path', 'message'],
                            'properties' => [
                                'path' => ['type' => 'string'],
                                'message' => ['type' => 'string'],
                                'keyword' => ['type' => 'string'],
                            ],
                            'additionalProperties' => true,
                        ],
                    ],
                    'errors_by_path' => [
                        'type' => 'object',
                        'additionalProperties' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                    ],
                    'allowed_methods' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                    ],
                ],
                'additionalProperties' => true,
            ],
            'ResourceObject' => [
                'type' => 'object',
                'required' => ['type', 'id'],
                'properties' => [
                    'type' => ['type' => 'string'],
                    'id' => ['type' => 'string'],
                    'attributes' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                    'relationships' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                    'meta' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                ],
                'additionalProperties' => false,
            ],
            'JsonApiDocument' => [
                'type' => 'object',
                'required' => ['data'],
                'properties' => [
                    'data' => [
                        'oneOf' => [
                            ['$ref' => '#/components/schemas/ResourceObject'],
                            [
                                'type' => 'array',
                                'items' => ['$ref' => '#/components/schemas/ResourceObject'],
                            ],
                            ['type' => 'null'],
                        ],
                    ],
                    'included' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/ResourceObject'],
                    ],
                    'meta' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                    'links' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                    ],
                ],
                'additionalProperties' => false,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $compiledSchema
     * @param array<string, true> $hiddenFields
     *
     * @return array<string, array<string, mixed>>
     */
    public static function buildBundleSchemas(
        string $entityType,
        string $bundle,
        string $resourceType,
        array $compiledSchema,
        string $fieldsSchemaName,
        string $resourceSchemaName,
        string $documentSchemaName,
        string $collectionSchemaName,
        array $hiddenFields,
        ?LoggerInterface $logger = null,
    ): array {
        $rawProperties = [];
        if (array_key_exists('properties', $compiledSchema)) {
            if (is_array($compiledSchema['properties'])) {
                $rawProperties = $compiledSchema['properties'];
            } else {
                $logger?->warning('OpenAPI bundle schema has non-array "properties"; ignoring properties.', [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'actual_type' => get_debug_type($compiledSchema['properties']),
                ]);
            }
        }

        $properties = [];
        foreach ($rawProperties as $fieldName => $fieldSchema) {
            if (!is_string($fieldName) || $fieldName === '' || !is_array($fieldSchema)) {
                $logger?->warning('Skipping malformed OpenAPI property definition.', [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'field' => (string) $fieldName,
                    'actual_type' => get_debug_type($fieldSchema),
                ]);
                continue;
            }

            if (isset($hiddenFields[$fieldName])) {
                continue;
            }

            $properties[$fieldName] = $fieldSchema;
        }

        $required = [];
        if (array_key_exists('required', $compiledSchema)) {
            if (!is_array($compiledSchema['required'])) {
                $logger?->warning('OpenAPI bundle schema has non-array "required"; ignoring required list.', [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                    'actual_type' => get_debug_type($compiledSchema['required']),
                ]);
            } else {
                foreach ($compiledSchema['required'] as $requiredField) {
                    if (!is_string($requiredField) || $requiredField === '') {
                        $logger?->warning('Skipping invalid OpenAPI required field entry.', [
                            'entity_type' => $entityType,
                            'bundle' => $bundle,
                            'actual_type' => get_debug_type($requiredField),
                        ]);
                        continue;
                    }

                    if (isset($hiddenFields[$requiredField])) {
                        continue;
                    }

                    $required[] = $requiredField;
                }
            }
        }

        $title = is_string($compiledSchema['title'] ?? null) && $compiledSchema['title'] !== ''
            ? $compiledSchema['title']
            : $bundle;

        $additionalProperties = is_bool($compiledSchema['additionalProperties'] ?? null)
            ? $compiledSchema['additionalProperties']
            : false;

        $fieldsSchema = [
            'type' => 'object',
            'title' => $title,
            'properties' => $properties,
            'additionalProperties' => $additionalProperties,
        ];

        if (is_string($compiledSchema['description'] ?? null) && $compiledSchema['description'] !== '') {
            $fieldsSchema['description'] = $compiledSchema['description'];
        }

        $labelTemplate = is_string($compiledSchema['x-phrame-label-template'] ?? null)
            && $compiledSchema['x-phrame-label-template'] !== ''
            ? $compiledSchema['x-phrame-label-template']
            : null;

        if ($labelTemplate !== null) {
            $fieldsSchema['x-phrame-label-template'] = $labelTemplate;
        }

        if ($required !== []) {
            $fieldsSchema['required'] = $required;
        }

        $resourceAttributesProperties = array_merge($properties, [
            'state' => [
                'type' => 'string',
                'enum' => WorkflowState::values(),
            ],
            'created_at' => ['type' => 'string', 'format' => 'date-time'],
            'updated_at' => ['type' => 'string', 'format' => 'date-time'],
            'created_by' => ['type' => 'string'],
            'updated_by' => ['type' => 'string'],
        ]);

        $resourceAttributesSchema = [
            'type' => 'object',
            'properties' => $resourceAttributesProperties,
            'additionalProperties' => $additionalProperties,
        ];
        if ($required !== []) {
            $resourceAttributesSchema['required'] = $required;
        }

        $resourceSchema = [
            'type' => 'object',
            'description' => sprintf('JSON:API resource for %s/%s.', $entityType, $bundle),
            'required' => ['type', 'id', 'attributes'],
            'properties' => [
                'type' => ['type' => 'string', 'const' => $resourceType],
                'id' => ['type' => 'string'],
                'attributes' => $resourceAttributesSchema,
                'relationships' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                ],
                'meta' => [
                    'type' => 'object',
                    'properties' => [
                        'revision_id' => ['type' => 'string'],
                        'display_label' => ['type' => 'string'],
                    ],
                    'additionalProperties' => true,
                ],
            ],
            'additionalProperties' => false,
        ];

        if ($labelTemplate !== null) {
            $resourceSchema['x-phrame-label-template'] = $labelTemplate;
        }

        $documentSchema = [
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => ['$ref' => '#/components/schemas/' . $resourceSchemaName],
                'included' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/ResourceObject'],
                ],
                'meta' => ['type' => 'object', 'additionalProperties' => true],
                'links' => ['type' => 'object', 'additionalProperties' => true],
            ],
            'additionalProperties' => false,
        ];

        $collectionSchema = [
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/' . $resourceSchemaName],
                ],
                'included' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/ResourceObject'],
                ],
                'meta' => ['type' => 'object', 'additionalProperties' => true],
                'links' => ['type' => 'object', 'additionalProperties' => true],
            ],
            'additionalProperties' => false,
        ];

        return [
            $fieldsSchemaName => $fieldsSchema,
            $resourceSchemaName => $resourceSchema,
            $documentSchemaName => $documentSchema,
            $collectionSchemaName => $collectionSchema,
        ];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function queryParam(string $name, array $schema, string $description): array
    {
        return [
            'name' => $name,
            'in' => 'query',
            'required' => false,
            'description' => $description,
            'schema' => $schema,
        ];
    }

    /**
     * @param array<string, mixed>|bool $additionalProperties
     * @param array<string, array<string, mixed>> $properties
     *
     * @return array<string, mixed>
     */
    public static function deepObjectQueryParam(
        string $name,
        string $description,
        array|bool $additionalProperties = true,
        array $properties = [],
    ): array {
        $schema = [
            'type' => 'object',
        ];

        if ($properties !== []) {
            $schema['properties'] = $properties;
        }

        $schema['additionalProperties'] = $additionalProperties;

        return [
            'name' => $name,
            'in' => 'query',
            'required' => false,
            'description' => $description,
            'style' => 'deepObject',
            'explode' => true,
            'schema' => $schema,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function dryRunParam(): array
    {
        return self::queryParam('dry_run', ['type' => 'boolean'], 'Preview changes without persisting');
    }

    /**
     * @return array<string, mixed>
     */
    public static function idempotencyHeaderParam(): array
    {
        return [
            'name' => ApiResponder::IDEMPOTENCY_KEY_HEADER,
            'in' => 'header',
            'required' => false,
            'description' => 'Optional idempotency key for safe retries',
            'schema' => ['type' => 'string'],
        ];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    public static function dualJsonRequestBody(array $schema): array
    {
        return [
            'required' => true,
            'content' => [
                self::JSON_API_MEDIA_TYPE => [
                    'schema' => $schema,
                ],
                ApiResponder::JSON_CONTENT_TYPE => [
                    'schema' => $schema,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function ifNoneMatchHeaderParam(): array
    {
        return [
            'name' => 'If-None-Match',
            'in' => 'header',
            'required' => false,
            'description' => 'Conditional ETag for public-read caching (returns 304 Not Modified on match)',
            'schema' => ['type' => 'string'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function cacheableJsonApiResponse(string $description, string $schemaName): array
    {
        $response = self::jsonApiResponse($description, $schemaName);
        $response['headers'] = self::cacheResponseHeaders();

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public static function notModifiedResponse(): array
    {
        return [
            'description' => 'Not Modified (ETag matched If-None-Match on public read)',
            'headers' => self::cacheResponseHeaders(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function jsonApiResponse(string $description, string $schemaName): array
    {
        return [
            'description' => $description,
            'content' => [
                self::JSON_API_MEDIA_TYPE => [
                    'schema' => ['$ref' => '#/components/schemas/' . $schemaName],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function problemResponse(string $description): array
    {
        return [
            'description' => $description,
            'content' => [
                self::PROBLEM_MEDIA_TYPE => [
                    'schema' => ['$ref' => '#/components/schemas/ProblemDetails'],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function cacheResponseHeaders(): array
    {
        return [
            'ETag' => [
                'description' => 'Strong SHA-256 entity tag emitted on anonymous public reads',
                'schema' => ['type' => 'string'],
            ],
            'Cache-Control' => [
                'description' => 'Caching policy ("public, max-age=..." for public reads; "private, no-store" when authenticated)',
                'schema' => ['type' => 'string'],
            ],
        ];
    }
}
