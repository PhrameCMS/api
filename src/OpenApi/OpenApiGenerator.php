<?php

declare(strict_types=1);

namespace PhrameCms\Api\OpenApi;

use InvalidArgumentException;
use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Event\OpenApiAlterEvent;
use PhrameCms\Api\OpenApi\Support\BundlePathsBuilder;
use PhrameCms\Api\OpenApi\Support\OpenApiComponentsBuilder;
use PhrameCms\Api\OpenApi\Support\StaticPathsBuilder;
use PhrameCms\Api\Support\FieldVisibility;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

final readonly class OpenApiGenerator implements OpenApiGeneratorInterface
{
    public const string OPENAPI_VERSION = '3.1.0';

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
        $schemas = OpenApiComponentsBuilder::baseSchemas();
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

                $bundleSchemas = OpenApiComponentsBuilder::buildBundleSchemas(
                    entityType: $entityType,
                    bundle: $bundle,
                    resourceType: $resourceType,
                    compiledSchema: $compiledSchema,
                    fieldsSchemaName: $fieldsSchemaName,
                    resourceSchemaName: $resourceSchemaName,
                    documentSchemaName: $documentSchemaName,
                    collectionSchemaName: $collectionSchemaName,
                    hiddenFields: FieldVisibility::hiddenFields($this->schemaRegistry, $entityType, $bundle),
                );

                foreach ($bundleSchemas as $schemaName => $schemaDefinition) {
                    $schemas[$schemaName] = $schemaDefinition;
                }

                $bundlePaths = BundlePathsBuilder::build(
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

        foreach (StaticPathsBuilder::build($this->publicOpenApi) as $path => $pathItem) {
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
}
