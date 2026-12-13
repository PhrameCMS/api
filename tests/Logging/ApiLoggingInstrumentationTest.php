<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Logging;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Api\ApiModule;
use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\OpenApi\OpenApiGenerator;
use PhrameCms\Api\Tests\Http\TestApiHarness;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Core\Container\ContainerBuilder;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\Contract\BundleSchemaCompilerInterface;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use RuntimeException;
use Throwable;

final class ApiLoggingInstrumentationTest extends TestCase
{
    public function testApiResponderLogs5xxAdapterFailuresWithoutLeakingCredentialsOrHeaders(): void
    {
        $psr17 = new Psr17Factory();
        $loggerFactory = new RecordingLoggerChannelFactory();
        $responder = new ApiResponder(
            responseFactory: $psr17,
            streamFactory: $psr17,
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17, debug: false),
            loggerFactory: $loggerFactory,
        );

        $contentException = new RuntimeException('Hydration invariant broken');
        $contentRoute = new Route(
            name: 'api.content.update',
            methods: ['PATCH'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: static fn(): never => throw new RuntimeException('unused'),
        );
        $contentRequest = $psr17
            ->createServerRequest('PATCH', '/api/v1/content/node/article/ent_42?api_key=secret_query_123')
            ->withHeader('Authorization', 'Bearer phrame_super_secret_token_abc')
            ->withHeader('Cookie', 'PHRAME_SESSION=super_secret_cookie_xyz')
            ->withBody($psr17->createStream('{"data":{"attributes":{"password":"top_secret_password"}}}'))
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $contentRoute)
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'ent_42',
            ]);

        $response500 = $responder->fromThrowable($contentException, $contentRequest);
        self::assertSame(500, $response500->getStatusCode());

        self::assertSame('api', ApiResponder::LOG_CHANNEL);

        $apiRecords = $loggerFactory->recordsFor('api');
        self::assertCount(1, $apiRecords);
        self::assertSame('error', $apiRecords[0]['level']);
        self::assertSame('Unhandled exception in API adapter.', $apiRecords[0]['message']);
        self::assertSame([
            'exception' => $contentException,
            'status' => 500,
            'http_method' => 'PATCH',
            'http_path' => '/api/v1/content/node/article/ent_42',
            'route' => 'api.content.update',
            'entity_type' => 'node',
            'bundle' => 'article',
            'entity_id' => 'ent_42',
        ], $apiRecords[0]['context']);

        // Ensure request body, Authorization header, Cookie header, and query params never leak into logs
        $serializedContext = json_encode($this->normalizeContextForLeakCheck($apiRecords[0]['context']), JSON_THROW_ON_ERROR);
        $logDump = $apiRecords[0]['message'] . ' ' . $serializedContext;
        foreach ([
            'phrame_super_secret_token_abc',
            'super_secret_cookie_xyz',
            'secret_query_123',
            'top_secret_password',
            'Authorization',
            'Cookie',
        ] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $logDump);
        }

        // 503 HttpException on config route logs status 503 + config_name (no content keys)
        $configException = new HttpException(503, 'Upstream unavailable');
        $configRoute = new Route(
            name: 'api.config.set',
            methods: ['PUT'],
            path: '/api/v1/config/{name}',
            handler: static fn(): never => throw new RuntimeException('unused'),
        );
        $configRequest = $psr17
            ->createServerRequest('PUT', '/api/v1/config/system.site')
            ->withAttribute(HttpKernel::ROUTE_ATTRIBUTE, $configRoute)
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['name' => 'system.site']);

        $response503 = $responder->fromThrowable($configException, $configRequest);
        self::assertSame(503, $response503->getStatusCode());

        self::assertSame('api', ApiResponder::LOG_CHANNEL);

        $apiRecords = $loggerFactory->recordsFor('api');
        self::assertCount(2, $apiRecords);
        self::assertSame('error', $apiRecords[1]['level']);
        self::assertSame([
            'exception' => $configException,
            'status' => 503,
            'http_method' => 'PUT',
            'http_path' => '/api/v1/config/system.site',
            'route' => 'api.config.set',
            'config_name' => 'system.site',
        ], $apiRecords[1]['context']);

        // Wrapped storage errors (EntityException with previous, ConfigException I/O) also return 500 and log
        $bareRequest = $psr17->createServerRequest('GET', '/api/v1/schema');
        $wrappedEntityError = new EntityException('DB failure', 0, new RuntimeException('SQLITE_BUSY'));
        $storageConfigError = new ConfigException('Failed to read configuration file.');

        self::assertSame(500, $responder->fromThrowable($wrappedEntityError, $bareRequest)->getStatusCode());
        self::assertSame(500, $responder->fromThrowable($storageConfigError, $bareRequest)->getStatusCode());

        self::assertSame('api', ApiResponder::LOG_CHANNEL);

        $apiRecords = $loggerFactory->recordsFor('api');
        self::assertCount(4, $apiRecords);
        self::assertSame([
            'exception' => $wrappedEntityError,
            'status' => 500,
            'http_method' => 'GET',
            'http_path' => '/api/v1/schema',
        ], $apiRecords[2]['context']);
        self::assertSame([
            'exception' => $storageConfigError,
            'status' => 500,
            'http_method' => 'GET',
            'http_path' => '/api/v1/schema',
        ], $apiRecords[3]['context']);
    }

    public function testApiResponderDoesNotLogExpected4xxClientResponses(): void
    {
        $psr17 = new Psr17Factory();
        $loggerFactory = new RecordingLoggerChannelFactory();
        $responder = new ApiResponder(
            responseFactory: $psr17,
            streamFactory: $psr17,
            problemDetailsResponder: new ProblemDetailsResponder($psr17, $psr17, debug: false),
            loggerFactory: $loggerFactory,
        );
        $request = $psr17->createServerRequest('POST', '/api/v1/content/node/article');

        $clientExceptions = [
            400 => new HttpException(400, 'Bad request'),
            401 => new HttpException(401, 'Unauthorized'),
            403 => new AuthorizationException('Forbidden'),
            404 => EntityNotFoundException::forId('missing_1'),
            409 => new SchemaConflictException('Already exists'),
            422 => ValidationException::fromResult(ValidationResult::invalid([new ValidationError('title', 'Required', 'required')])),
            499 => new HttpException(499, 'Client closed request'),
        ];

        foreach ($clientExceptions as $expectedStatus => $exception) {
            self::assertSame($expectedStatus, $responder->fromThrowable($exception, $request)->getStatusCode());
        }

        self::assertSame(422, $responder->fromThrowable(new EntityException('Bad field'), $request)->getStatusCode());
        self::assertSame(422, $responder->fromThrowable(new ConfigException('Bad config'), $request)->getStatusCode());
        self::assertSame([], $loggerFactory->recordsFor(ApiResponder::LOG_CHANNEL));
    }

    public function testOpenApiGeneratorEmitsWarningsForAnomaliesAndSkippedEntriesWithoutWarningOnValidSchemas(): void
    {
        $harness = new TestApiHarness();
        $container = $harness->kernel->container();
        $registry = $container->get(EntitySchemaRegistryInterface::class);
        $realCompiler = $container->get(BundleSchemaCompilerInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);
        self::assertInstanceOf(BundleSchemaCompilerInterface::class, $realCompiler);

        $registry->saveEntityType(new EntityTypeDefinition('node', 'Node'));
        $registry->saveBundle(new BundleDefinition('node', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('node', 'secret', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'title', 'Title', required: true, apiVisible: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('node', 'article', 'secret', 'Secret', required: true, apiVisible: false));

        // 1. Valid compiled schemas (including intentionally hidden apiVisible: false fields) produce zero warnings
        self::assertSame('api', OpenApiGenerator::LOG_CHANNEL);
        $cleanLoggerFactory = new RecordingLoggerChannelFactory();
        $cleanGenerator = new OpenApiGenerator(
            schemaCompiler: $realCompiler,
            schemaRegistry: $registry,
            loggerFactory: $cleanLoggerFactory,
        );
        $cleanSpec = $cleanGenerator->generate();
        self::assertArrayHasKey('node--article.Fields', TestApiHarness::arr(TestApiHarness::arr($cleanSpec['components'])['schemas']));
        self::assertSame([], $cleanLoggerFactory->recordsFor('api'));

        // Bundle omitting optional 'properties' and 'required' keys also produces zero warnings
        $minimalLoggerFactory = new RecordingLoggerChannelFactory();
        $minimalSpec = (new OpenApiGenerator(
            schemaCompiler: $this->createStubCompiler([
                'node' => [
                    'minimal' => ['type' => 'object'],
                ],
            ]),
            loggerFactory: $minimalLoggerFactory,
        ))->generate();
        $minimalFields = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::arr($minimalSpec['components'])['schemas'])['node--minimal.Fields']);
        self::assertSame([], $minimalFields['properties']);
        self::assertArrayNotHasKey('required', $minimalFields);
        self::assertSame([], $minimalLoggerFactory->recordsFor('api'));

        // 2. Anomalous compiled schemas emit structured warnings on the 'api' channel and skip invalid entries
        $anomalousCompiler = $this->createStubCompiler([
            '   ' => [
                'orphan' => ['type' => 'object', 'properties' => []],
            ],
            'node' => [
                '   ' => ['type' => 'object', 'properties' => []],
                'broken_props' => [
                    'type' => 'object',
                    'properties' => 'not-an-array',
                    'required' => 'not-an-array',
                ],
                'article' => [
                    'type' => 'object',
                    'properties' => [
                        0 => ['type' => 'string'],
                        '' => ['type' => 'string'],
                        'bad_prop' => 'not-a-schema',
                        'secret' => ['type' => 'string'],
                        'title' => ['type' => 'string'],
                    ],
                    'required' => [123, '', 'secret', 'title'],
                ],
            ],
        ]);

        $loggerFactory = new RecordingLoggerChannelFactory();
        $generator = new OpenApiGenerator(
            schemaCompiler: $anomalousCompiler,
            schemaRegistry: $registry,
            loggerFactory: $loggerFactory,
        );

        $spec = $generator->generate();
        $schemas = TestApiHarness::arr(TestApiHarness::arr($spec['components'])['schemas']);
        $paths = TestApiHarness::arr($spec['paths']);

        // Skipped empty entity type & bundle do not produce broken paths or schemas
        self::assertArrayNotHasKey('/api/v1/content/   /orphan', $paths);
        self::assertArrayNotHasKey('/api/v1/content/node/   ', $paths);
        self::assertArrayNotHasKey('   --orphan.Fields', $schemas);
        self::assertArrayNotHasKey('node--   .Fields', $schemas);

        // Valid fields survive while malformed entries and hidden fields are omitted
        $articleFields = TestApiHarness::arr($schemas['node--article.Fields']);
        self::assertSame(['title' => ['type' => 'string']], $articleFields['properties']);
        self::assertSame(['title'], $articleFields['required']);

        $brokenFields = TestApiHarness::arr($schemas['node--broken_props.Fields']);
        self::assertSame([], $brokenFields['properties']);
        self::assertArrayNotHasKey('required', $brokenFields);

        $warnings = $loggerFactory->recordsFor('api');
        self::assertCount(9, $warnings);

        foreach ($warnings as $record) {
            self::assertSame('warning', $record['level']);
        }

        // 0: empty entity type
        self::assertSame('Skipping OpenAPI bundle definitions for empty entity type.', $warnings[0]['message']);
        self::assertSame(['entity_type' => '   ', 'bundle_count' => 1], $warnings[0]['context']);

        // 1: empty bundle name under 'node'
        self::assertSame('Skipping OpenAPI bundle definition with empty bundle name.', $warnings[1]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => '   '], $warnings[1]['context']);

        // 2..4: malformed property definitions on 'node'/'article'
        self::assertSame('Skipping malformed OpenAPI property definition.', $warnings[2]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => 'article', 'field' => '0', 'actual_type' => 'array'], $warnings[2]['context']);
        self::assertSame('Skipping malformed OpenAPI property definition.', $warnings[3]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => 'article', 'field' => '', 'actual_type' => 'array'], $warnings[3]['context']);
        self::assertSame('Skipping malformed OpenAPI property definition.', $warnings[4]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => 'article', 'field' => 'bad_prop', 'actual_type' => 'string'], $warnings[4]['context']);

        // 5..6: malformed required entries on 'node'/'article'
        self::assertSame('Skipping invalid OpenAPI required field entry.', $warnings[5]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => 'article', 'actual_type' => 'int'], $warnings[5]['context']);
        self::assertSame('Skipping invalid OpenAPI required field entry.', $warnings[6]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => 'article', 'actual_type' => 'string'], $warnings[6]['context']);

        // 7..8: non-array properties & required on 'node'/'broken_props'
        self::assertSame('OpenAPI bundle schema has non-array "properties"; ignoring properties.', $warnings[7]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => 'broken_props', 'actual_type' => 'string'], $warnings[7]['context']);
        self::assertSame('OpenAPI bundle schema has non-array "required"; ignoring required list.', $warnings[8]['message']);
        self::assertSame(['entity_type' => 'node', 'bundle' => 'broken_props', 'actual_type' => 'string'], $warnings[8]['context']);

        // 3. Component schema name collision emits warnings on the 'api' channel
        $collisionLoggerFactory = new RecordingLoggerChannelFactory();
        $collisionGenerator = new OpenApiGenerator(
            schemaCompiler: $this->createStubCompiler([
                'a--b' => [
                    'c' => ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                ],
                'a' => [
                    'b--c' => ['type' => 'object', 'properties' => ['y' => ['type' => 'string']]],
                ],
            ]),
            loggerFactory: $collisionLoggerFactory,
        );
        $collisionGenerator->generate();

        $collisionWarnings = $collisionLoggerFactory->recordsFor(OpenApiGenerator::LOG_CHANNEL);
        self::assertCount(4, $collisionWarnings);
        foreach ($collisionWarnings as $record) {
            self::assertSame('warning', $record['level']);
            self::assertSame('OpenAPI component schema collision detected; overwriting existing schema.', $record['message']);
        }
        self::assertSame(['entity_type' => 'a--b', 'bundle' => 'c', 'schema' => 'a--b--c.Fields'], $collisionWarnings[0]['context']);
        self::assertSame(['entity_type' => 'a--b', 'bundle' => 'c', 'schema' => 'a--b--c.Resource'], $collisionWarnings[1]['context']);
        self::assertSame(['entity_type' => 'a--b', 'bundle' => 'c', 'schema' => 'a--b--c.Document'], $collisionWarnings[2]['context']);
        self::assertSame(['entity_type' => 'a--b', 'bundle' => 'c', 'schema' => 'a--b--c.CollectionDocument'], $collisionWarnings[3]['context']);
    }

    public function testApiModuleWiresLoggerFactoryWithoutDuplicatingHttpKernel5xxLogsOrExposingLogRoutes(): void
    {
        $loggerFactory = new RecordingLoggerChannelFactory();
        $generatorFailure = new RuntimeException('Simulated OpenAPI generator crash');

        $overrideModule = new class ($loggerFactory, $generatorFailure) implements ModuleInterface {
            public function __construct(
                private readonly LoggerChannelFactoryInterface $loggerFactory,
                private readonly RuntimeException $generatorFailure,
            ) {}

            public function name(): string
            {
                return 'test.logging_override';
            }

            public function dependencies(): array
            {
                return [ApiModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $factory = $this->loggerFactory;
                $builder->singleton(
                    LoggerChannelFactoryInterface::class,
                    static fn(): LoggerChannelFactoryInterface => $factory,
                );

                $failure = $this->generatorFailure;
                $builder->singleton(
                    OpenApiGeneratorInterface::class,
                    static fn(): OpenApiGeneratorInterface => new class ($failure) implements OpenApiGeneratorInterface {
                        public function __construct(
                            private readonly RuntimeException $failure,
                        ) {}

                        public function generate(): array
                        {
                            throw $this->failure;
                        }
                    },
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new ApiModule(),
            $overrideModule,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        $routeCollection = $container->get(RouteCollection::class);
        $psr17 = $container->get(Psr17Factory::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        self::assertInstanceOf(RouteCollection::class, $routeCollection);
        self::assertInstanceOf(Psr17Factory::class, $psr17);

        // RFC 005 Section 1.4 & 6: public REST API MUST NOT expose operational log endpoints
        foreach ($routeCollection->all() as $route) {
            self::assertStringNotContainsString('/log', strtolower($route->path));
        }

        // Dispatch through HttpKernel: OpenApiController catches exception and delegates to ApiResponder.
        // 'api' logs the error once; 'routing' MUST NOT emit a duplicate 5xx error log.
        $response = $httpKernel->handle(
            $psr17->createServerRequest('GET', '/api/v1/openapi.json')
                ->withHeader('Authorization', 'Bearer phrame_secret_must_not_log')
                ->withHeader('Cookie', 'session=must_not_log'),
        );
        self::assertSame(500, $response->getStatusCode());

        self::assertSame('api', ApiResponder::LOG_CHANNEL);

        $apiRecords = $loggerFactory->recordsFor('api');
        self::assertCount(1, $apiRecords);
        self::assertSame('error', $apiRecords[0]['level']);
        self::assertSame('Unhandled exception in API adapter.', $apiRecords[0]['message']);
        self::assertSame($generatorFailure, $apiRecords[0]['context']['exception']);
        self::assertSame(500, $apiRecords[0]['context']['status']);
        self::assertSame('GET', $apiRecords[0]['context']['http_method']);
        self::assertSame('/api/v1/openapi.json', $apiRecords[0]['context']['http_path']);
        self::assertSame('api.openapi', $apiRecords[0]['context']['route']);

        $routingErrorRecords = array_values(array_filter(
            $loggerFactory->recordsFor('routing'),
            static fn(array $record): bool => $record['level'] === 'error',
        ));
        self::assertSame([], $routingErrorRecords);
    }

    public function testApiModuleWiresLoggerFactoryIntoOpenApiGeneratorAndSupportsContainerWithoutLoggerFactory(): void
    {
        // 1. Kernel boot wires LoggerChannelFactoryInterface into OpenApiGenerator
        $loggerFactory = new RecordingLoggerChannelFactory();
        $anomalousCompiler = $this->createStubCompiler([
            'node' => [
                'article' => [
                    'type' => 'object',
                    'properties' => 'invalid-properties',
                ],
            ],
        ]);

        $overrideModule = new class ($loggerFactory, $anomalousCompiler) implements ModuleInterface {
            public function __construct(
                private readonly LoggerChannelFactoryInterface $loggerFactory,
                private readonly BundleSchemaCompilerInterface $compiler,
            ) {}

            public function name(): string
            {
                return 'test.openapi_logging_override';
            }

            public function dependencies(): array
            {
                return [ApiModule::NAME];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $factory = $this->loggerFactory;
                $builder->singleton(
                    LoggerChannelFactoryInterface::class,
                    static fn(): LoggerChannelFactoryInterface => $factory,
                );

                $compiler = $this->compiler;
                $builder->singleton(
                    BundleSchemaCompilerInterface::class,
                    static fn(): BundleSchemaCompilerInterface => $compiler,
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new ApiModule(),
            $overrideModule,
        ]);
        $kernel->boot();

        $openApiGenerator = $kernel->container()->get(OpenApiGenerator::class);
        self::assertInstanceOf(OpenApiGenerator::class, $openApiGenerator);
        $openApiGenerator->generate();

        $warnings = $loggerFactory->recordsFor('api');
        self::assertCount(1, $warnings);
        self::assertSame('warning', $warnings[0]['level']);
        self::assertSame('OpenAPI bundle schema has non-array "properties"; ignoring properties.', $warnings[0]['message']);

        // 2. Standalone container without LoggerChannelFactoryInterface still resolves ApiResponder & OpenApiGenerator cleanly
        $psr17 = new Psr17Factory();
        $builder = new ContainerBuilder();
        $builder->singleton(ResponseFactoryInterface::class, static fn(): ResponseFactoryInterface => $psr17);
        $builder->singleton(StreamFactoryInterface::class, static fn(): StreamFactoryInterface => $psr17);
        $builder->singleton(
            ProblemDetailsResponder::class,
            static fn(): ProblemDetailsResponder => new ProblemDetailsResponder($psr17, $psr17),
        );
        $builder->singleton(
            BundleSchemaCompilerInterface::class,
            static fn(): BundleSchemaCompilerInterface => $anomalousCompiler,
        );
        (new ApiModule())->register($builder);
        $standaloneContainer = $builder->build();

        $standaloneResponder = $standaloneContainer->get(ApiResponder::class);
        $standaloneGenerator = $standaloneContainer->get(OpenApiGenerator::class);
        self::assertInstanceOf(ApiResponder::class, $standaloneResponder);
        self::assertInstanceOf(OpenApiGenerator::class, $standaloneGenerator);

        self::assertSame(
            500,
            $standaloneResponder->fromThrowable(
                new RuntimeException('No logger registered'),
                $psr17->createServerRequest('GET', '/api/v1/test'),
            )->getStatusCode(),
        );
        self::assertSame('3.1.0', $standaloneGenerator->generate()['openapi']);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function normalizeContextForLeakCheck(array $context): array
    {
        $normalized = [];
        foreach ($context as $key => $value) {
            if ($value instanceof Throwable) {
                $normalized[$key] = $value::class . ': ' . $value->getMessage();
            } else {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $compiled
     */
    private function createStubCompiler(array $compiled): BundleSchemaCompilerInterface
    {
        return new readonly class ($compiled) implements BundleSchemaCompilerInterface {
            /**
             * @param array<string, array<string, array<string, mixed>>> $compiled
             */
            public function __construct(
                private array $compiled,
            ) {}

            public function compile(string $entityType, string $bundle): array
            {
                return $this->compiled[$entityType][$bundle] ?? [];
            }

            public function compileAll(): array
            {
                return $this->compiled;
            }
        };
    }
}
