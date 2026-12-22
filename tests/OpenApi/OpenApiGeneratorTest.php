<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\OpenApi;

use InvalidArgumentException;
use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Event\OpenApiAlterEvent;
use PhrameCms\Api\OpenApi\OpenApiGenerator;
use PhrameCms\Api\Tests\Http\TestApiHarness;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PHPUnit\Framework\TestCase;

final class OpenApiGeneratorTest extends TestCase
{
    public function testConstructorValidatesTitleVersionAndServers(): void
    {
        $compiler = $this->createStubCompiler([]);

        $invalidCases = [
            ['title' => '', 'version' => '1.0.0', 'servers' => [['url' => '/']]],
            ['title' => '   ', 'version' => '1.0.0', 'servers' => [['url' => '/']]],
            ['title' => 'API', 'version' => '', 'servers' => [['url' => '/']]],
            ['title' => 'API', 'version' => '   ', 'servers' => [['url' => '/']]],
            ['title' => 'API', 'version' => '1.0.0', 'servers' => [['url' => '   ']]],
        ];

        foreach ($invalidCases as $case) {
            try {
                new OpenApiGenerator(
                    schemaCompiler: $compiler,
                    title: $case['title'],
                    version: $case['version'],
                    servers: $case['servers'],
                );
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        try {
            /** @phpstan-ignore argument.type */
            new OpenApiGenerator(schemaCompiler: $compiler, servers: []);
            self::fail('Expected InvalidArgumentException for empty servers.');
        } catch (InvalidArgumentException $e) {
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testGeneratesValidOpenApi31DocumentWithDynamicBundlesFieldsAndAlterEvent(): void
    {
        $harness = new TestApiHarness();
        $container = $harness->kernel->container();
        $registry = $container->get(EntitySchemaRegistryInterface::class);
        $compiler = $container->get(BundleSchemaCompilerInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);
        self::assertInstanceOf(BundleSchemaCompilerInterface::class, $compiler);

        $listenerProvider = new ListenerProvider();
        $listenerProvider->addListener(OpenApiAlterEvent::class, static function (OpenApiAlterEvent $event): void {
            /** @var array<string, mixed> $paths */
            $paths = is_array($event->spec['paths'] ?? null) ? $event->spec['paths'] : [];
            $paths['/api/v1/health'] = [
                'get' => [
                    'operationId' => 'system.health',
                    'responses' => ['200' => ['description' => 'Healthy']],
                ],
            ];
            $event->spec['paths'] = $paths;

            /** @var array<string, mixed> $components */
            $components = is_array($event->spec['components'] ?? null) ? $event->spec['components'] : [];
            /** @var array<string, mixed> $schemas */
            $schemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
            $schemas['HealthStatus'] = [
                'type' => 'object',
                'properties' => ['status' => ['type' => 'string']],
            ];
            $components['schemas'] = $schemas;
            $event->spec['components'] = $components;
        });

        $generator = new OpenApiGenerator(
            schemaCompiler: $compiler,
            eventDispatcher: new EventDispatcher($listenerProvider),
            title: 'Custom PhrameCMS API',
            version: '1.2.3',
            servers: [['url' => 'https://api.example.test', 'description' => 'Primary']],
            publicOpenApi: true,
        );

        self::assertInstanceOf(OpenApiGeneratorInterface::class, $generator);

        // 1. Empty site (0 bundles): verify full base schemas, securitySchemes, static paths, and alter event output
        $emptySpec = $generator->generate();
        self::assertSame('3.1.0', $emptySpec['openapi']);
        self::assertSame(['title' => 'Custom PhrameCMS API', 'version' => '1.2.3'], $emptySpec['info']);
        self::assertSame([['url' => 'https://api.example.test', 'description' => 'Primary']], $emptySpec['servers']);
        self::assertSame([['bearerAuth' => []]], $emptySpec['security']);

        $components = TestApiHarness::arr($emptySpec['components']);
        self::assertSame([
            'bearerAuth' => [
                'type' => 'http',
                'scheme' => 'bearer',
                'description' => 'Bearer token authentication.',
            ],
        ], $components['securitySchemes']);

        $schemas = TestApiHarness::arr($components['schemas']);
        self::assertSame([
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
        ], $schemas['ProblemDetails']);

        self::assertSame([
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
        ], $schemas['ResourceObject']);

        self::assertSame([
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
        ], $schemas['JsonApiDocument']);

        self::assertArrayHasKey('HealthStatus', $schemas);

        $paths = TestApiHarness::arr($emptySpec['paths']);
        $this->assertStaticPathsExact($paths, expectPublicOpenApi: true);
        self::assertArrayHasKey('/api/v1/health', $paths);

        // 2. Dynamically add `node` entity type and `article` bundle with `title` (required) + `body` (optional)
        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article', 'Editorial article bundle'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'body', 'text'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'slug', 'slug'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'body', 'Body', required: false));

        $afterArticle = $generator->generate();
        $articleSchemas = TestApiHarness::arr(TestApiHarness::arr($afterArticle['components'])['schemas']);
        $articlePaths = TestApiHarness::arr($afterArticle['paths']);

        self::assertArrayHasKey('node--article.Fields', $articleSchemas);
        self::assertArrayHasKey('node--article.Resource', $articleSchemas);
        self::assertArrayHasKey('node--article.Document', $articleSchemas);
        self::assertArrayHasKey('node--article.CollectionDocument', $articleSchemas);

        $fieldsSchema = TestApiHarness::arr($articleSchemas['node--article.Fields']);
        self::assertSame('Article', $fieldsSchema['title']);
        self::assertSame('Editorial article bundle', $fieldsSchema['description']);
        self::assertFalse($fieldsSchema['additionalProperties']);
        self::assertSame(['title'], $fieldsSchema['required']);
        $fieldProps = TestApiHarness::arr($fieldsSchema['properties']);
        self::assertArrayHasKey('title', $fieldProps);
        self::assertArrayHasKey('body', $fieldProps);
        self::assertArrayNotHasKey('slug', $fieldProps);

        $this->assertBundlePathsExact($articlePaths, 'node', 'article', 'node--article');

        // 3. Dynamically attach `slug` (required) -> spec immediately reflects new field & required marker
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'slug', 'Slug', required: true));

        $afterSlug = $generator->generate();
        $updatedSchemas = TestApiHarness::arr(TestApiHarness::arr($afterSlug['components'])['schemas']);
        $updatedFields = TestApiHarness::arr($updatedSchemas['node--article.Fields']);
        $updatedFieldProps = TestApiHarness::arr($updatedFields['properties']);
        self::assertArrayHasKey('slug', $updatedFieldProps);
        self::assertSame(['slug', 'title'], $updatedFields['required']);

        self::assertArrayNotHasKey('x-phrame-label-template', $updatedFields);

        self::assertSame([
            'type' => 'object',
            'description' => 'JSON:API resource for node/article.',
            'required' => ['type', 'id', 'attributes'],
            'properties' => [
                'type' => ['type' => 'string', 'const' => 'node--article'],
                'id' => ['type' => 'string'],
                'attributes' => [
                    'type' => 'object',
                    'properties' => array_merge($updatedFieldProps, [
                        'state' => [
                            'type' => 'string',
                            'enum' => ['draft', 'in_review', 'published', 'archived'],
                        ],
                        'created_at' => ['type' => 'string', 'format' => 'date-time'],
                        'updated_at' => ['type' => 'string', 'format' => 'date-time'],
                        'created_by' => ['type' => 'string'],
                        'updated_by' => ['type' => 'string'],
                    ]),
                    'additionalProperties' => false,
                    'required' => ['slug', 'title'],
                ],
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
        ], $updatedSchemas['node--article.Resource']);

        // 4. Bundle with labelTemplate preserves x-phrame-label-template in OpenAPI schemas
        $registry->saveEntityType(new EntityTypeDefinition('profile', 'Profile'));
        $registry->saveBundle(new BundleDefinition(
            entityType: 'profile',
            id: 'person',
            label: 'Person',
            description: 'Person profile',
            labelTemplate: '{first_name} {last_name}',
        ));
        $registry->saveFieldStorage(new FieldStorageDefinition('profile', 'first_name', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('profile', 'last_name', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('profile', 'person', 'first_name', 'First Name', required: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('profile', 'person', 'last_name', 'Last Name', required: true));

        $afterPerson = $generator->generate();
        $personSchemas = TestApiHarness::arr(TestApiHarness::arr($afterPerson['components'])['schemas']);
        $personFields = TestApiHarness::arr($personSchemas['profile--person.Fields']);
        $personResource = TestApiHarness::arr($personSchemas['profile--person.Resource']);
        $personResourceProps = TestApiHarness::arr($personResource['properties']);
        $personMetaProps = TestApiHarness::arr(TestApiHarness::arr($personResourceProps['meta'])['properties']);

        self::assertSame('{first_name} {last_name}', $personFields['x-phrame-label-template']);
        self::assertSame('{first_name} {last_name}', $personResource['x-phrame-label-template']);
        self::assertSame(['type' => 'string'], $personMetaProps['display_label']);
        self::assertArrayNotHasKey('displayLabel', $personMetaProps);
        self::assertArrayNotHasKey('revisionId', $personMetaProps);

        self::assertSame([
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => ['$ref' => '#/components/schemas/node--article.Resource'],
                'included' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/ResourceObject'],
                ],
                'meta' => ['type' => 'object', 'additionalProperties' => true],
                'links' => ['type' => 'object', 'additionalProperties' => true],
            ],
            'additionalProperties' => false,
        ], $updatedSchemas['node--article.Document']);

        self::assertSame([
            'type' => 'object',
            'required' => ['data'],
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/node--article.Resource'],
                ],
                'included' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/ResourceObject'],
                ],
                'meta' => ['type' => 'object', 'additionalProperties' => true],
                'links' => ['type' => 'object', 'additionalProperties' => true],
            ],
            'additionalProperties' => false,
        ], $updatedSchemas['node--article.CollectionDocument']);
    }

    public function testPrivateOpenApiFallbacksAndDeterministicBundleOrdering(): void
    {
        $compiler = $this->createStubCompiler([
            'taxonomy' => [
                'tag' => [
                    'title' => '',
                    'type' => 'object',
                    'x-phrame-label-template' => '',
                    'properties' => ['name' => ['type' => 'string']],
                    'required' => ['name', ''],
                ],
            ],
            'node' => [
                'page' => [
                    'title' => 'Page',
                    'type' => 'object',
                    'x-phrame-label-template' => 123,
                    'properties' => [],
                    'additionalProperties' => false,
                ],
                'article' => [
                    'title' => 'Article',
                    'type' => 'object',
                    'x-phrame-label-template' => '{title}',
                    'properties' => ['title' => ['type' => 'string']],
                    'required' => ['title'],
                    'additionalProperties' => true,
                ],
            ],
        ]);

        $generator = new OpenApiGenerator(
            schemaCompiler: $compiler,
            publicOpenApi: false,
        );

        $spec = $generator->generate();
        $paths = TestApiHarness::arr($spec['paths']);
        $this->assertStaticPathsExact($paths, expectPublicOpenApi: false);

        $schemas = TestApiHarness::arr($spec['components'])['schemas'];
        self::assertIsArray($schemas);
        self::assertTrue(TestApiHarness::arr($schemas['node--article.Fields'])['additionalProperties']);
        self::assertFalse(TestApiHarness::arr($schemas['node--page.Fields'])['additionalProperties']);
        self::assertFalse(TestApiHarness::arr($schemas['taxonomy--tag.Fields'])['additionalProperties']);
        self::assertSame('tag', TestApiHarness::arr($schemas['taxonomy--tag.Fields'])['title']);
        self::assertSame(['name'], TestApiHarness::arr($schemas['taxonomy--tag.Fields'])['required']);
        self::assertArrayNotHasKey('required', TestApiHarness::arr($schemas['node--page.Fields']));
        self::assertSame('{title}', TestApiHarness::arr($schemas['node--article.Fields'])['x-phrame-label-template']);
        self::assertSame('{title}', TestApiHarness::arr($schemas['node--article.Resource'])['x-phrame-label-template']);
        self::assertArrayNotHasKey('x-phrame-label-template', TestApiHarness::arr($schemas['taxonomy--tag.Fields']));
        self::assertArrayNotHasKey('x-phrame-label-template', TestApiHarness::arr($schemas['taxonomy--tag.Resource']));
        self::assertArrayNotHasKey('x-phrame-label-template', TestApiHarness::arr($schemas['node--page.Fields']));
        self::assertArrayNotHasKey('x-phrame-label-template', TestApiHarness::arr($schemas['node--page.Resource']));

        $schemaKeys = array_keys($schemas);
        $nodeArticlePos = array_search('node--article.Fields', $schemaKeys, true);
        $nodePagePos = array_search('node--page.Fields', $schemaKeys, true);
        $taxonomyTagPos = array_search('taxonomy--tag.Fields', $schemaKeys, true);
        self::assertIsInt($nodeArticlePos);
        self::assertIsInt($nodePagePos);
        self::assertIsInt($taxonomyTagPos);
        self::assertLessThan($nodePagePos, $nodeArticlePos);
        self::assertLessThan($taxonomyTagPos, $nodePagePos);
    }

    public function testExcludesApiVisibleFalseFieldsFromOpenApiSchemasAndRequiredLists(): void
    {
        $harness = new TestApiHarness();
        $container = $harness->kernel->container();
        $registry = $container->get(EntitySchemaRegistryInterface::class);
        $compiler = $container->get(BundleSchemaCompilerInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);
        self::assertInstanceOf(BundleSchemaCompilerInterface::class, $compiler);

        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveBundle(new BundleDefinition('node', 'internal_only', 'Internal Only'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'internal_code', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'secret_notes', 'text'));

        // Bundle with mix of visible and hidden (both required and optional) fields
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true, apiVisible: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'internal_code', 'Internal Code', required: true, apiVisible: false));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'secret_notes', 'Secret Notes', required: false, apiVisible: false));

        // Bundle whose ONLY required field is apiVisible: false -> `required` key must be omitted cleanly
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'internal_only', 'internal_code', 'Internal Code', required: true, apiVisible: false));

        $generator = new OpenApiGenerator(
            schemaCompiler: $compiler,
            schemaRegistry: $registry,
        );

        $spec = $generator->generate();
        $schemas = TestApiHarness::arr(TestApiHarness::arr($spec['components'])['schemas']);

        $articleFields = TestApiHarness::arr($schemas['node--article.Fields']);
        $articleFieldProps = TestApiHarness::arr($articleFields['properties']);
        self::assertArrayHasKey('title', $articleFieldProps);
        self::assertArrayNotHasKey('internal_code', $articleFieldProps);
        self::assertArrayNotHasKey('secret_notes', $articleFieldProps);
        self::assertSame(['title'], $articleFields['required']);

        $articleResourceAttrs = TestApiHarness::arr(
            TestApiHarness::arr(TestApiHarness::arr($schemas['node--article.Resource'])['properties'])['attributes'],
        );
        $articleResourceProps = TestApiHarness::arr($articleResourceAttrs['properties']);
        self::assertArrayHasKey('title', $articleResourceProps);
        self::assertArrayHasKey('state', $articleResourceProps);
        self::assertArrayNotHasKey('internal_code', $articleResourceProps);
        self::assertArrayNotHasKey('secret_notes', $articleResourceProps);
        self::assertSame(['title'], $articleResourceAttrs['required']);

        $internalFields = TestApiHarness::arr($schemas['node--internal_only.Fields']);
        self::assertSame([], $internalFields['properties']);
        self::assertArrayNotHasKey('required', $internalFields);

        $internalResourceAttrs = TestApiHarness::arr(
            TestApiHarness::arr(TestApiHarness::arr($schemas['node--internal_only.Resource'])['properties'])['attributes'],
        );
        self::assertArrayNotHasKey('internal_code', TestApiHarness::arr($internalResourceAttrs['properties']));
        self::assertArrayNotHasKey('required', $internalResourceAttrs);
    }

    public function testGeneratedComponentSchemasEmitStrictlySnakeCasePropertyKeys(): void
    {
        $compiler = $this->createStubCompiler([
            'node' => [
                'article' => [
                    'title' => 'Article',
                    'type' => 'object',
                    'properties' => [
                        'title' => ['type' => 'string'],
                        'published_slug' => ['type' => 'string'],
                    ],
                    'required' => ['title'],
                    'additionalProperties' => false,
                ],
            ],
        ]);

        $generator = new OpenApiGenerator(schemaCompiler: $compiler);
        $spec = $generator->generate();
        $schemas = TestApiHarness::arr(TestApiHarness::arr($spec['components'])['schemas']);

        foreach ($schemas as $schemaName => $schema) {
            self::assertIsArray($schema);
            $this->assertSchemaPropertyKeysAreSnakeCase($schema, 'components.schemas.' . (string) $schemaName);
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     */
    private function assertSchemaPropertyKeysAreSnakeCase(array $schema, string $path): void
    {
        if (isset($schema['properties']) && is_array($schema['properties'])) {
            foreach ($schema['properties'] as $propName => $propSchema) {
                $propKey = (string) $propName;
                self::assertMatchesRegularExpression(
                    '/\A[a-z][a-z0-9_]*\z/',
                    $propKey,
                    sprintf('Property "%s" at %s.properties must be snake_case.', $propKey, $path),
                );
                if (is_array($propSchema)) {
                    $this->assertSchemaPropertyKeysAreSnakeCase($propSchema, sprintf('%s.properties.%s', $path, $propKey));
                }
            }
        }

        if (isset($schema['required']) && is_array($schema['required'])) {
            foreach ($schema['required'] as $reqName) {
                if (is_string($reqName)) {
                    self::assertMatchesRegularExpression(
                        '/\A[a-z][a-z0-9_]*\z/',
                        $reqName,
                        sprintf('Required entry "%s" at %s.required must be snake_case.', $reqName, $path),
                    );
                }
            }
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            $this->assertSchemaPropertyKeysAreSnakeCase($schema['items'], $path . '.items');
        }

        if (isset($schema['additionalProperties']) && is_array($schema['additionalProperties'])) {
            $this->assertSchemaPropertyKeysAreSnakeCase($schema['additionalProperties'], $path . '.additionalProperties');
        }

        foreach (['oneOf', 'anyOf', 'allOf'] as $combinator) {
            if (isset($schema[$combinator]) && is_array($schema[$combinator])) {
                foreach ($schema[$combinator] as $index => $branch) {
                    if (is_array($branch)) {
                        $this->assertSchemaPropertyKeysAreSnakeCase($branch, sprintf('%s.%s.%s', $path, $combinator, (string) $index));
                    }
                }
            }
        }
    }

    /**
     * @param array<array-key, mixed> $paths
     */
    private function assertBundlePathsExact(
        array $paths,
        string $entityType,
        string $bundle,
        string $resourceType,
    ): void {
        $collectionPath = sprintf('/api/v1/content/%s/%s', $entityType, $bundle);
        $itemPath = $collectionPath . '/{id}';
        $revisionsPath = $itemPath . '/revisions';
        $transitionsPath = $itemPath . '/transitions';
        $fieldsRef = '#/components/schemas/' . $resourceType . '.Fields';
        $docRef = '#/components/schemas/' . $resourceType . '.Document';
        $collRef = '#/components/schemas/' . $resourceType . '.CollectionDocument';

        $idPathParam = [
            'name' => 'id',
            'in' => 'path',
            'required' => true,
            'schema' => ['type' => 'string'],
        ];

        self::assertSame([
            'get' => [
                'operationId' => sprintf('content.%s.%s.list', $entityType, $bundle),
                'summary' => sprintf('List %s (%s) entities', $bundle, $entityType),
                'tags' => ['Content'],
                'security' => [
                    ['bearerAuth' => []],
                    [],
                ],
                'parameters' => [
                    [
                        'name' => 'filter',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Field filter conditions (combined with AND); supports bounded filter[any_of][0..9][field] OR filter groups (1 level deep)',
                        'style' => 'deepObject',
                        'explode' => true,
                        'schema' => [
                            'type' => 'object',
                            'properties' => [
                                'any_of' => [
                                    'type' => 'array',
                                    'minItems' => 1,
                                    'maxItems' => 10,
                                    'description' => 'Optional list of 1-10 non-empty filter maps combined with logical OR (fields within each branch combine with logical AND; the group is AND-ed with top-level filters; 1 level deep)',
                                    'items' => [
                                        'type' => 'object',
                                        'minProperties' => 1,
                                        'additionalProperties' => true,
                                    ],
                                ],
                            ],
                            'additionalProperties' => true,
                        ],
                    ],
                    [
                        'name' => 'sort',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Comma-separated sort fields (prefix with "-" for descending)',
                        'schema' => ['type' => 'string'],
                    ],
                    [
                        'name' => 'page[limit]',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Page size',
                        'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
                    ],
                    [
                        'name' => 'page[offset]',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Page offset',
                        'schema' => ['type' => 'integer', 'minimum' => 0],
                    ],
                    [
                        'name' => 'fields',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Sparse fieldset selection keyed by resource type or bundle',
                        'style' => 'deepObject',
                        'explode' => true,
                        'schema' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    ],
                    [
                        'name' => 'include',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Comma-separated relationship names to include',
                        'schema' => ['type' => 'string'],
                    ],
                    $this->ifNoneMatchParam(),
                ],
                'responses' => [
                    '200' => $this->cacheableJsonApiResponse('Paginated entity collection', $collRef),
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
                    $this->idempotencyParam(),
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
                                        'type' => ['type' => 'string', 'const' => $resourceType],
                                        'id' => ['type' => 'string'],
                                        'attributes' => ['$ref' => $fieldsRef],
                                        'relationships' => ['type' => 'object', 'additionalProperties' => true],
                                    ],
                                ],
                                'state' => ['type' => 'string', 'enum' => ['draft', 'in_review', 'published', 'archived']],
                                'meta' => ['type' => 'object', 'additionalProperties' => true],
                            ],
                        ],
                        [
                            'type' => 'object',
                            'required' => ['fields'],
                            'properties' => [
                                'id' => ['type' => 'string'],
                                'fields' => ['$ref' => $fieldsRef],
                                'state' => ['type' => 'string', 'enum' => ['draft', 'in_review', 'published', 'archived']],
                                'log_message' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ]),
                'responses' => [
                    '201' => $this->jsonApiResponse('Created entity', $docRef),
                    '200' => $this->jsonApiResponse('Dry-run preview without persistence', $docRef),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '409' => $this->problemResponse('Entity already exists'),
                    '422' => $this->problemResponse('Validation error'),
                ],
            ],
        ], $paths[$collectionPath]);

        self::assertSame([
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
                    [
                        'name' => 'fields',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Sparse fieldset selection keyed by resource type or bundle',
                        'style' => 'deepObject',
                        'explode' => true,
                        'schema' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
                    ],
                    [
                        'name' => 'include',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Comma-separated relationship names to include',
                        'schema' => ['type' => 'string'],
                    ],
                    $this->ifNoneMatchParam(),
                ],
                'responses' => [
                    '200' => $this->cacheableJsonApiResponse('Entity resource', $docRef),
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
                    $this->idempotencyParam(),
                ],
                'requestBody' => $this->dualJsonRequestBody([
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
                ]),
                'responses' => [
                    '200' => $this->jsonApiResponse('Updated entity (or dry-run preview)', $docRef),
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
                    $this->idempotencyParam(),
                ],
                'responses' => [
                    '200' => $this->jsonApiResponse('Deletion confirmation (or dry-run preview)', '#/components/schemas/JsonApiDocument'),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '404' => $this->problemResponse('Entity not found'),
                    '409' => $this->problemResponse('Entity is still referenced by another entity'),
                    '422' => $this->problemResponse('Invalid query parameters'),
                ],
            ],
        ], $paths[$itemPath]);

        self::assertSame([
            'parameters' => [$idPathParam],
            'get' => [
                'operationId' => sprintf('content.%s.%s.revisions', $entityType, $bundle),
                'summary' => sprintf('List revisions for a %s (%s) entity', $bundle, $entityType),
                'tags' => ['Content'],
                'responses' => [
                    '200' => $this->jsonApiResponse('Revision history', '#/components/schemas/JsonApiDocument'),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '404' => $this->problemResponse('Entity not found'),
                ],
            ],
        ], $paths[$revisionsPath]);

        self::assertSame([
            'parameters' => [$idPathParam],
            'post' => [
                'operationId' => sprintf('content.%s.%s.transition', $entityType, $bundle),
                'summary' => sprintf('Transition workflow state for a %s (%s) entity', $bundle, $entityType),
                'tags' => ['Content'],
                'parameters' => [
                    $this->dryRunParam(),
                    $this->idempotencyParam(),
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
                                                'state' => ['type' => 'string', 'enum' => ['draft', 'in_review', 'published', 'archived']],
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
                                'state' => ['type' => 'string', 'enum' => ['draft', 'in_review', 'published', 'archived']],
                                'log_message' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ]),
                'responses' => [
                    '200' => $this->jsonApiResponse('Transitioned entity (or dry-run preview)', $docRef),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '404' => $this->problemResponse('Entity not found'),
                    '422' => $this->problemResponse('Invalid transition or validation error'),
                ],
            ],
        ], $paths[$transitionsPath]);
    }

    /**
     * @param array<array-key, mixed> $paths
     */
    private function assertStaticPathsExact(array $paths, bool $expectPublicOpenApi): void
    {
        $jsonApiDoc = '#/components/schemas/JsonApiDocument';

        self::assertSame([
            'get' => [
                'operationId' => 'config.list',
                'summary' => 'List configuration names',
                'tags' => ['Config'],
                'parameters' => [
                    [
                        'name' => 'prefix',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Filter configuration names by prefix',
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'responses' => [
                    '200' => $this->jsonApiResponse('Configuration names', $jsonApiDoc),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '422' => $this->problemResponse('Invalid query parameters'),
                ],
            ],
        ], $paths['/api/v1/config']);

        self::assertSame([
            'get' => [
                'operationId' => 'config.diff',
                'summary' => 'Diff active configuration against sync storage or snapshot',
                'tags' => ['Config'],
                'parameters' => [
                    [
                        'name' => 'prefix',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Configuration name prefix',
                        'schema' => ['type' => 'string'],
                    ],
                    [
                        'name' => 'snapshot_id',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Snapshot ID to diff against',
                        'schema' => ['type' => 'string'],
                    ],
                ],
                'responses' => [
                    '200' => $this->jsonApiResponse('Configuration diff', $jsonApiDoc),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '404' => $this->problemResponse('Snapshot not found'),
                    '422' => $this->problemResponse('Invalid diff parameters'),
                ],
            ],
        ], $paths['/api/v1/config/diff']);

        self::assertSame([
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
                    '200' => $this->jsonApiResponse('Configuration object', $jsonApiDoc),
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
                    $this->idempotencyParam(),
                ],
                'requestBody' => $this->dualJsonRequestBody([
                    'type' => 'object',
                    'additionalProperties' => true,
                ]),
                'responses' => [
                    '200' => $this->jsonApiResponse('Updated configuration (or dry-run preview)', $jsonApiDoc),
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
                    [
                        'name' => 'reason',
                        'in' => 'query',
                        'required' => false,
                        'description' => 'Audit reason for deletion',
                        'schema' => ['type' => 'string'],
                    ],
                    $this->idempotencyParam(),
                ],
                'responses' => [
                    '200' => $this->jsonApiResponse('Deletion confirmation (or dry-run preview)', $jsonApiDoc),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '404' => $this->problemResponse('Configuration not found'),
                    '422' => $this->problemResponse('Validation error'),
                ],
            ],
        ], $paths['/api/v1/config/{name}']);

        self::assertSame([
            'get' => [
                'operationId' => 'schema.index',
                'summary' => 'List compiled JSON Schemas for all entity bundles',
                'tags' => ['Schema'],
                'responses' => [
                    '200' => $this->jsonApiResponse('Compiled entity bundle schemas', $jsonApiDoc),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                ],
            ],
        ], $paths['/api/v1/schema']);

        self::assertSame([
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
                    '200' => $this->jsonApiResponse('Compiled bundle schemas for entity type', $jsonApiDoc),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '404' => $this->problemResponse('Entity type not found'),
                ],
            ],
        ], $paths['/api/v1/schema/entities/{entity_type}']);

        self::assertSame([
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
                    '200' => $this->jsonApiResponse('Compiled bundle schema', $jsonApiDoc),
                    '401' => $this->problemResponse('Authentication required'),
                    '403' => $this->problemResponse('Insufficient permissions'),
                    '404' => $this->problemResponse('Entity type or bundle not found'),
                ],
            ],
        ], $paths['/api/v1/schema/entities/{entity_type}/{bundle}']);

        $expectedOpenApiOp = [
            'operationId' => 'openapi.spec',
            'summary' => 'Get live OpenAPI 3.1.0 specification',
            'tags' => ['OpenAPI'],
            'responses' => [
                '200' => [
                    'description' => 'OpenAPI 3.1.0 JSON specification',
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'additionalProperties' => true,
                            ],
                        ],
                    ],
                ],
            ],
        ];
        if ($expectPublicOpenApi) {
            $expectedOpenApiOp['security'] = [];
        } else {
            $expectedOpenApiOp['responses']['401'] = $this->problemResponse('Authentication required');
        }

        self::assertSame(['get' => $expectedOpenApiOp], $paths['/api/v1/openapi.json']);
    }

    /**
     * @return array<string, mixed>
     */
    private function dryRunParam(): array
    {
        return [
            'name' => 'dry_run',
            'in' => 'query',
            'required' => false,
            'description' => 'Preview changes without persisting',
            'schema' => ['type' => 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function idempotencyParam(): array
    {
        return [
            'name' => 'Idempotency-Key',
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
    private function dualJsonRequestBody(array $schema): array
    {
        return [
            'required' => true,
            'content' => [
                'application/vnd.api+json' => [
                    'schema' => $schema,
                ],
                'application/json' => [
                    'schema' => $schema,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function ifNoneMatchParam(): array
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
    private function cacheableJsonApiResponse(string $description, string $schemaRef): array
    {
        $response = $this->jsonApiResponse($description, $schemaRef);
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
    private function jsonApiResponse(string $description, string $schemaRef): array
    {
        return [
            'description' => $description,
            'content' => [
                'application/vnd.api+json' => [
                    'schema' => ['$ref' => $schemaRef],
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
                'application/problem+json' => [
                    'schema' => ['$ref' => '#/components/schemas/ProblemDetails'],
                ],
            ],
        ];
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $compiledAll
     */
    private function createStubCompiler(array $compiledAll): BundleSchemaCompilerInterface
    {
        return new readonly class ($compiledAll) implements BundleSchemaCompilerInterface {
            /**
             * @param array<string, array<string, array<string, mixed>>> $compiledAll
             */
            public function __construct(
                private array $compiledAll,
            ) {}

            public function compile(string $entityType, string $bundle): array
            {
                return $this->compiledAll[$entityType][$bundle] ?? [];
            }

            public function compileAll(): array
            {
                return $this->compiledAll;
            }
        };
    }
}
