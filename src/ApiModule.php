<?php

declare(strict_types=1);

namespace PhrameCms\Api;

use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Http\ConfigController;
use PhrameCms\Api\Http\ContentController;
use PhrameCms\Api\Http\OpenApiController;
use PhrameCms\Api\Http\SchemaController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\OpenApi\OpenApiGenerator;
use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Api\Routing\ApiRouteProvider;
use PhrameCms\Api\Serializer\ResourceSerializer;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\RoutingModule;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;

final class ApiModule implements ModuleInterface
{
    public const string NAME = 'phrame.api';

    /**
     * @param non-empty-list<array{url: string, description?: string}> $servers
     */
    public function __construct(
        private readonly string $title = 'PhrameCMS API',
        private readonly string $version = '0.1.0',
        private readonly array $servers = [['url' => '/']],
        private readonly bool $publicOpenApi = true,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @return list<string>
     */
    public function dependencies(): array
    {
        return [
            RoutingModule::NAME,
            EntityModule::NAME,
            ConfigModule::NAME,
        ];
    }

    public function register(ContainerBuilderInterface $builder): void
    {
        $builder->singleton(QueryParser::class, static fn(): QueryParser => new QueryParser());
        $builder->alias(QueryParserInterface::class, QueryParser::class);

        $builder->singleton(ResourceSerializer::class, static fn(): ResourceSerializer => new ResourceSerializer());
        $builder->alias(ResourceSerializerInterface::class, ResourceSerializer::class);

        $builder->singleton(
            ApiResponder::class,
            static fn(ContainerInterface $container): ApiResponder => new ApiResponder(
                responseFactory: self::resolveTyped($container, ResponseFactoryInterface::class),
                streamFactory: self::resolveTyped($container, StreamFactoryInterface::class),
                problemDetailsResponder: self::resolveTyped($container, ProblemDetailsResponder::class),
            ),
        );

        $builder->singleton(
            ContentController::class,
            static fn(ContainerInterface $container): ContentController => new ContentController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                queryParser: self::resolveTyped($container, QueryParserInterface::class),
                serializer: self::resolveTyped($container, ResourceSerializerInterface::class),
                responder: self::resolveTyped($container, ApiResponder::class),
            ),
        );

        $builder->singleton(
            ConfigController::class,
            static fn(ContainerInterface $container): ConfigController => new ConfigController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                queryParser: self::resolveTyped($container, QueryParserInterface::class),
                responder: self::resolveTyped($container, ApiResponder::class),
            ),
        );

        $builder->singleton(
            SchemaController::class,
            static fn(ContainerInterface $container): SchemaController => new SchemaController(
                operationBus: self::resolveTyped($container, OperationBus::class),
                responder: self::resolveTyped($container, ApiResponder::class),
            ),
        );

        $title = $this->title;
        $version = $this->version;
        $servers = $this->servers;
        $publicOpenApi = $this->publicOpenApi;

        $builder->singleton(
            OpenApiGenerator::class,
            static function (ContainerInterface $container) use ($title, $version, $servers, $publicOpenApi): OpenApiGenerator {
                $eventDispatcher = $container->has(EventDispatcherInterface::class)
                    ? self::resolveTyped($container, EventDispatcherInterface::class)
                    : null;

                return new OpenApiGenerator(
                    schemaCompiler: self::resolveTyped($container, BundleSchemaCompilerInterface::class),
                    eventDispatcher: $eventDispatcher,
                    title: $title,
                    version: $version,
                    servers: $servers,
                    publicOpenApi: $publicOpenApi,
                );
            },
        );
        $builder->alias(OpenApiGeneratorInterface::class, OpenApiGenerator::class);

        $builder->singleton(
            OpenApiController::class,
            static fn(ContainerInterface $container): OpenApiController => new OpenApiController(
                openApiGenerator: self::resolveTyped($container, OpenApiGeneratorInterface::class),
                responder: self::resolveTyped($container, ApiResponder::class),
            ),
        );

        $builder->singleton(
            ApiRouteProvider::class,
            static fn(ContainerInterface $container): ApiRouteProvider => new ApiRouteProvider(
                container: $container,
                publicOpenApi: $publicOpenApi,
            ),
            [RouteProviderInterface::SERVICE_TAG],
        );
    }

    public function boot(ContainerInterface $container): void {}

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private static function resolveTyped(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new RuntimeException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
