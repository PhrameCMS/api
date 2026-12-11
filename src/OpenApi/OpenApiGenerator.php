<?php

declare(strict_types=1);

namespace PhrameCms\Api\OpenApi;

use InvalidArgumentException;
use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Event\OpenApiAlterEvent;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Workflow\WorkflowState;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class OpenApiGenerator implements OpenApiGeneratorInterface
{
    public const string OPENAPI_VERSION = '3.1.0';
    private const string JSON_API_MEDIA_TYPE = ApiResponder::JSON_API_CONTENT_TYPE;
    private const string PROBLEM_MEDIA_TYPE = 'application/problem+json';

    /** @var non-empty-list<array{url: string, description?: string}> */
    private array $servers;

    /**
     * @param non-empty-list<array{url: string, description?: string}> $servers
     */
    public function __construct(
        private BundleSchemaCompilerInterface $schemaCompiler,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private string $title = 'PhrameCMS API',
        private string $version = '0.1.0',
        array $servers = [['url' => '/']],
        private bool $publicOpenApi = true,
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
    ) {
        if (trim($title) === '') {
            throw new InvalidArgumentException('OpenAPI info title must not be empty.');
        }

        if (trim($version) === '') {
            throw new InvalidArgumentException('OpenAPI info version must not be empty.');
        }

        if ($servers === []) {
            throw new InvalidArgumentException('OpenAPI servers list must not be empty.');
        }

        foreach ($servers as $index => $server) {
            if (trim($server['url']) === '') {
                throw new InvalidArgumentException(sprintf('OpenAPI server at index %d must define a non-empty url.', $index));
            }
        }

        $this->servers = $servers;
    }

    public function generate(): array
    {
        $schemas = $this->baseSchemas();
        $paths = [];

        $compiledByType = $this->schemaCompiler->compileAll();
        ksort($compiledByType);

        foreach ($compiledByType as $entityType => $bundles) {
            ksort($bundles);

            foreach ($bundles as $bundle => $compiledSchema) {
                $resourceType = sprintf('%s--%s', $entityType, $bundle);
                $fieldsSchemaName = $resourceType . '.Fields';
                $resourceSchemaName = $resourceType . '.Resource';
                $documentSchemaName = $resourceType . '.Document';
                $collectionSchemaName = $resourceType . '.CollectionDocument';

                $bundleSchemas = $this->buildBundleSchemas(
                    entityType: $entityType,
                    bundle: $bundle,
                    resourceType: $resourceType,
                    compiledSchema: $compiledSchema,
                    fieldsSchemaName: $fieldsSchemaName,
                    resourceSchemaName: $resourceSchemaName,
                    documentSchemaName: $documentSchemaName,
                    collectionSchemaName: $collectionSchemaName,
                );

                foreach ($bundleSchemas as $schemaName => $schemaDefinition) {
                    $schemas[$schemaName] = $schemaDefinition;
                }

                $bundlePaths = $this->buildBundlePaths(
                    entityType: $entityType,
                    bundle: $bundle,
                    resourceType: $resourceType,
                    fieldsSchemaName: $fieldsSchemaName,
                    documentSchemaName: $documentSchemaName,
                    collectionSchemaName: $collectionSchemaName,
                );

                foreach ($bundlePaths as $path => $pathItem) {
                    $paths[$path] = $pathItem;
                }
            }
        }

        foreach ($this->buildStaticPaths() as $path => $pathItem) {
            $paths[$path] = $pathItem;
        }

        $spec = [
            'openapi' => self::OPENAPI_VERSION,
            'info' => [
                'title' => $this->title,
                'version' => $this->version,
            ],
            'servers' => $this->servers,
            'security' => [
                ['bearerAuth' => []],
            ],
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'Bearer token authentication.',
                    ],
                ],
                'schemas' => $schemas,
            ],
        ];

        if ($this->eventDispatcher !== null) {
            $event = new OpenApiAlterEvent($spec);
            $this->eventDispatcher->dispatch($event);
            $spec = $event->spec;
        }

        return $spec;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function baseSchemas(): array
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
     *
     * @return array<string, array<string, mixed>>
     */
    private function buildBundleSchemas(
        string $entityType,
        string $bundle,
        string $resourceType,
        array $compiledSchema,
        string $fieldsSchemaName,
        string $resourceSchemaName,
        string $documentSchemaName,
        string $collectionSchemaName,
    ): array {
        $hiddenFields = $this->resolveHiddenFields($entityType, $bundle);

        $rawProperties = is_array($compiledSchema['properties'] ?? null) ? $compiledSchema['properties'] : [];
        $properties = [];
        foreach ($rawProperties as $fieldName => $fieldSchema) {
            if (is_string($fieldName) && is_array($fieldSchema) && !isset($hiddenFields[$fieldName])) {
                $properties[$fieldName] = $fieldSchema;
            }
        }

        $required = [];
        if (is_array($compiledSchema['required'] ?? null)) {
            foreach ($compiledSchema['required'] as $requiredField) {
                if (is_string($requiredField) && $requiredField !== '' && !isset($hiddenFields[$requiredField])) {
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
            'createdAt' => ['type' => 'string', 'format' => 'date-time'],
            'updatedAt' => ['type' => 'string', 'format' => 'date-time'],
            'createdBy' => ['type' => 'string'],
            'updatedBy' => ['type' => 'string'],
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
                        'revisionId' => ['type' => 'string'],
                        'displayLabel' => ['type' => 'string'],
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
     * @return array<string, array<string, mixed>>
     */
    private function buildBundlePaths(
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

        $createRequestBody = $this->dualJsonRequestBody([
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

        $updateRequestBody = $this->dualJsonRequestBody([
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
                    'parameters' => [
                        $this->deepObjectQueryParam('filter', 'Field filter conditions'),
                        $this->queryParam('sort', ['type' => 'string'], 'Comma-separated sort fields (prefix with "-" for descending)'),
                        $this->queryParam('page[limit]', ['type' => 'integer', 'minimum' => 1, 'maximum' => 100], 'Page size'),
                        $this->queryParam('page[offset]', ['type' => 'integer', 'minimum' => 0], 'Page offset'),
                        $this->deepObjectQueryParam('fields', 'Sparse fieldset selection keyed by resource type or bundle', ['type' => 'string']),
                        $this->queryParam('include', ['type' => 'string'], 'Comma-separated relationship names to include'),
                        $this->ifNoneMatchHeaderParam(),
                    ],
                    'responses' => [
                        '200' => $this->cacheableJsonApiResponse('Paginated entity collection', $collectionSchemaName),
                        '304' => $this->notModifiedResponse(),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '422' => $this->problemResponse('Invalid query parameters'),
                    ],
                ],
                'post' => [
                    'operationId' => sprintf('content.%s.%s.create', $entityType, $bundle),
                    'summary' => sprintf('Create a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        $this->dryRunParam(),
                        $this->idempotencyHeaderParam(),
                    ],
                    'requestBody' => $createRequestBody,
                    'responses' => [
                        '201' => $this->jsonApiResponse('Created entity', $documentSchemaName),
                        '200' => $this->jsonApiResponse('Dry-run preview without persistence', $documentSchemaName),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '409' => $this->problemResponse('Entity already exists'),
                        '422' => $this->problemResponse('Validation error'),
                    ],
                ],
            ],
            $itemPath => [
                'parameters' => [$idPathParam],
                'get' => [
                    'operationId' => sprintf('content.%s.%s.get', $entityType, $bundle),
                    'summary' => sprintf('Get a %s (%s) entity by ID', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        $this->deepObjectQueryParam('fields', 'Sparse fieldset selection keyed by resource type or bundle', ['type' => 'string']),
                        $this->queryParam('include', ['type' => 'string'], 'Comma-separated relationship names to include'),
                        $this->ifNoneMatchHeaderParam(),
                    ],
                    'responses' => [
                        '200' => $this->cacheableJsonApiResponse('Entity resource', $documentSchemaName),
                        '304' => $this->notModifiedResponse(),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Entity not found'),
                        '422' => $this->problemResponse('Invalid query parameters'),
                    ],
                ],
                'patch' => [
                    'operationId' => sprintf('content.%s.%s.update', $entityType, $bundle),
                    'summary' => sprintf('Update a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        $this->dryRunParam(),
                        $this->idempotencyHeaderParam(),
                    ],
                    'requestBody' => $updateRequestBody,
                    'responses' => [
                        '200' => $this->jsonApiResponse('Updated entity (or dry-run preview)', $documentSchemaName),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Entity not found'),
                        '422' => $this->problemResponse('Validation error'),
                    ],
                ],
                'delete' => [
                    'operationId' => sprintf('content.%s.%s.delete', $entityType, $bundle),
                    'summary' => sprintf('Delete a %s (%s) entity', $bundle, $entityType),
                    'tags' => ['Content'],
                    'parameters' => [
                        $this->dryRunParam(),
                        $this->idempotencyHeaderParam(),
                    ],
                    'responses' => [
                        '200' => $this->jsonApiResponse('Deletion confirmation (or dry-run preview)', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Entity not found'),
                        '409' => $this->problemResponse('Entity is still referenced by another entity'),
                        '422' => $this->problemResponse('Invalid query parameters'),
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
                        '200' => $this->jsonApiResponse('Revision history', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Entity not found'),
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
                        $this->dryRunParam(),
                        $this->idempotencyHeaderParam(),
                    ],
                    'requestBody' => $this->dualJsonRequestBody([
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
                        '200' => $this->jsonApiResponse('Transitioned entity (or dry-run preview)', $documentSchemaName),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Entity not found'),
                        '422' => $this->problemResponse('Invalid transition or validation error'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function buildStaticPaths(): array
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

        if ($this->publicOpenApi) {
            $openApiOperation['security'] = [];
        }

        return [
            '/api/v1/config' => [
                'get' => [
                    'operationId' => 'config.list',
                    'summary' => 'List configuration names',
                    'tags' => ['Config'],
                    'parameters' => [
                        $this->queryParam('prefix', ['type' => 'string'], 'Filter configuration names by prefix'),
                    ],
                    'responses' => [
                        '200' => $this->jsonApiResponse('Configuration names', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '422' => $this->problemResponse('Invalid query parameters'),
                    ],
                ],
            ],
            '/api/v1/config/diff' => [
                'get' => [
                    'operationId' => 'config.diff',
                    'summary' => 'Diff active configuration against sync storage or snapshot',
                    'tags' => ['Config'],
                    'parameters' => [
                        $this->queryParam('prefix', ['type' => 'string'], 'Configuration name prefix'),
                        $this->queryParam('snapshot_id', ['type' => 'string'], 'Snapshot ID to diff against'),
                    ],
                    'responses' => [
                        '200' => $this->jsonApiResponse('Configuration diff', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Snapshot not found'),
                        '422' => $this->problemResponse('Invalid diff parameters'),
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
                        '200' => $this->jsonApiResponse('Configuration object', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Configuration not found'),
                        '422' => $this->problemResponse('Invalid configuration name'),
                    ],
                ],
                'put' => [
                    'operationId' => 'config.set',
                    'summary' => 'Create or update a configuration object',
                    'tags' => ['Config'],
                    'parameters' => [
                        $this->dryRunParam(),
                        $this->idempotencyHeaderParam(),
                    ],
                    'requestBody' => $this->dualJsonRequestBody([
                        'type' => 'object',
                        'additionalProperties' => true,
                    ]),
                    'responses' => [
                        '200' => $this->jsonApiResponse('Updated configuration (or dry-run preview)', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '422' => $this->problemResponse('Validation error'),
                    ],
                ],
                'delete' => [
                    'operationId' => 'config.delete',
                    'summary' => 'Delete a configuration object',
                    'tags' => ['Config'],
                    'parameters' => [
                        $this->dryRunParam(),
                        $this->queryParam('reason', ['type' => 'string'], 'Audit reason for deletion'),
                        $this->idempotencyHeaderParam(),
                    ],
                    'responses' => [
                        '200' => $this->jsonApiResponse('Deletion confirmation (or dry-run preview)', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Configuration not found'),
                        '422' => $this->problemResponse('Validation error'),
                    ],
                ],
            ],
            '/api/v1/schema' => [
                'get' => [
                    'operationId' => 'schema.index',
                    'summary' => 'List compiled JSON Schemas for all entity bundles',
                    'tags' => ['Schema'],
                    'responses' => [
                        '200' => $this->jsonApiResponse('Compiled entity bundle schemas', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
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
                        '200' => $this->jsonApiResponse('Compiled bundle schemas for entity type', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Entity type not found'),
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
                        '200' => $this->jsonApiResponse('Compiled bundle schema', 'JsonApiDocument'),
                        '401' => $this->problemResponse('Authentication required'),
                        '403' => $this->problemResponse('Insufficient permissions'),
                        '404' => $this->problemResponse('Entity type or bundle not found'),
                    ],
                ],
            ],
            '/api/v1/openapi.json' => [
                'get' => $openApiOperation,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function queryParam(string $name, array $schema, string $description): array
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
     * @param array<string, mixed> $additionalProperties
     *
     * @return array<string, mixed>
     */
    private function deepObjectQueryParam(
        string $name,
        string $description,
        array|bool $additionalProperties = true,
    ): array {
        return [
            'name' => $name,
            'in' => 'query',
            'required' => false,
            'description' => $description,
            'style' => 'deepObject',
            'explode' => true,
            'schema' => [
                'type' => 'object',
                'additionalProperties' => $additionalProperties,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function dryRunParam(): array
    {
        return $this->queryParam('dry_run', ['type' => 'boolean'], 'Preview changes without persisting');
    }

    /**
     * @return array<string, mixed>
     */
    private function idempotencyHeaderParam(): array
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
     * @return array<string, true>
     */
    private function resolveHiddenFields(string $entityType, string $bundle): array
    {
        if ($this->schemaRegistry === null) {
            return [];
        }

        $hidden = [];
        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!$instance->apiVisible) {
                $hidden[$instance->fieldName] = true;
            }
        }

        return $hidden;
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function dualJsonRequestBody(array $schema): array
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
    private function ifNoneMatchHeaderParam(): array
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
     * @return array<string, array<string, mixed>>
     */
    private function cacheResponseHeaders(): array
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

    /**
     * @return array<string, mixed>
     */
    private function cacheableJsonApiResponse(string $description, string $schemaName): array
    {
        $response = $this->jsonApiResponse($description, $schemaName);
        $response['headers'] = $this->cacheResponseHeaders();

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function notModifiedResponse(): array
    {
        return [
            'description' => 'Not Modified (ETag matched If-None-Match on public read)',
            'headers' => $this->cacheResponseHeaders(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonApiResponse(string $description, string $schemaName): array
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
    private function problemResponse(string $description): array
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
}
