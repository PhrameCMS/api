<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Api\ApiModule;
use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Event\OpenApiAlterEvent;
use PhrameCms\Api\Http\OpenApiController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Routing\ApiRouteProvider;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\UserModule;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use stdClass;

final class OpenApiAndModuleTest extends TestCase
{
    public function testApiModuleMetadataAndCleanKernelBootWithoutUserModule(): void
    {
        $module = new ApiModule(
            title: 'Standalone API',
            version: '2.0.0',
            servers: [['url' => 'https://cms.example.test']],
        );

        self::assertSame('phrame.api', $module->name());
        self::assertSame(['phrame.routing', 'phrame.entity', 'phrame.config'], $module->dependencies());

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            $module,
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        $routeCollection = $container->get(RouteCollection::class);
        $psr17 = $container->get(Psr17Factory::class);

        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        self::assertInstanceOf(RouteCollection::class, $routeCollection);
        self::assertInstanceOf(Psr17Factory::class, $psr17);

        self::assertCount(27, $routeCollection->all());
        self::assertTrue($routeCollection->has('api.openapi'));
        self::assertTrue($routeCollection->has('api.content.list'));
        self::assertTrue($routeCollection->has('api.content.create'));
        self::assertTrue($routeCollection->has('api.content.get'));
        self::assertTrue($routeCollection->has('api.content.update'));
        self::assertTrue($routeCollection->has('api.content.delete'));
        self::assertTrue($routeCollection->has('api.content.revisions'));
        self::assertTrue($routeCollection->has('api.content.transition'));
        self::assertTrue($routeCollection->has('api.config.list'));
        self::assertTrue($routeCollection->has('api.config.diff'));
        self::assertTrue($routeCollection->has('api.config.get'));
        self::assertTrue($routeCollection->has('api.config.set'));
        self::assertTrue($routeCollection->has('api.config.delete'));
        self::assertTrue($routeCollection->has('api.schema.index'));
        self::assertTrue($routeCollection->has('api.schema.entity_type'));
        self::assertTrue($routeCollection->has('api.schema.bundle'));

        foreach ($routeCollection->all() as $route) {
            if ($route->name === 'api.content.list' || $route->name === 'api.content.get') {
                self::assertSame(['optional_auth' => true], $route->meta);
            } elseif ($route->name === 'api.openapi') {
                self::assertSame(['public' => true], $route->meta);
            } else {
                self::assertSame([], $route->meta, sprintf('Route "%s" must require strict Bearer auth.', $route->name));
            }
        }

        $response = $httpKernel->handle($psr17->createServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertNotSame('', $response->getHeaderLine('X-Correlation-Id'));

        $decoded = TestApiHarness::decodeJson($response);
        self::assertSame('3.1.0', $decoded['openapi']);
        self::assertSame(['title' => 'Standalone API', 'version' => '2.0.0'], $decoded['info']);
        self::assertSame([['url' => 'https://cms.example.test']], $decoded['servers']);
    }

    public function testEndToEndHttpKernelOpenApiEndpointUpdatesLiveAndDispatchesAlterEvent(): void
    {
        $listenerProvider = new ListenerProvider();
        $listenerProvider->addListener(OpenApiAlterEvent::class, static function (OpenApiAlterEvent $event): void {
            $event->spec['x-phrame-altered'] = true;
        });

        $eventModule = new class ($listenerProvider) implements ModuleInterface {
            public function __construct(
                private readonly ListenerProvider $listenerProvider,
            ) {}

            public function name(): string
            {
                return 'test.events';
            }

            public function dependencies(): array
            {
                return [];
            }

            public function register(ContainerBuilderInterface $builder): void
            {
                $provider = $this->listenerProvider;
                $builder->singleton(
                    EventDispatcherInterface::class,
                    static fn(): EventDispatcherInterface => new EventDispatcher($provider),
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new UserModule(),
            $eventModule,
            new ApiModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        $operationBus = $container->get(OperationBus::class);
        $psr17 = $container->get(Psr17Factory::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        self::assertInstanceOf(OperationBus::class, $operationBus);
        self::assertInstanceOf(Psr17Factory::class, $psr17);

        // Seed article bundle initially without fields so empty `properties` object serialization is exercised
        $ctx = new ExecutionContext(TestApiHarness::systemActor('system'), 'seed-openapi');
        $operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], $ctx));
        $operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], $ctx));

        // 1. Public OpenAPI endpoint accessible without bearer token even with UserModule active
        $initialRes = $httpKernel->handle(
            $psr17->createServerRequest('GET', '/api/v1/openapi.json')
                ->withHeader('X-Correlation-Id', 'openapi-corr-1'),
        );
        self::assertSame(200, $initialRes->getStatusCode());
        self::assertSame('application/json', $initialRes->getHeaderLine('Content-Type'));
        self::assertSame('', $initialRes->getHeaderLine('Cache-Control'));
        self::assertSame('openapi-corr-1', $initialRes->getHeaderLine('X-Correlation-Id'));

        $rawInitial = (string) $initialRes->getBody();
        $objectDecoded = json_decode($rawInitial, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $objectDecoded);
        $objComponents = $objectDecoded->components ?? null;
        self::assertInstanceOf(stdClass::class, $objComponents);
        $objSchemas = $objComponents->schemas ?? null;
        self::assertInstanceOf(stdClass::class, $objSchemas);
        $objArticleFields = $objSchemas->{'node--article.Fields'} ?? null;
        self::assertInstanceOf(stdClass::class, $objArticleFields);
        self::assertInstanceOf(stdClass::class, $objArticleFields->properties ?? null);

        // Verify raw JSON security serialization:
        // - Top-level security: [{"bearerAuth": []}]
        // - Public /api/v1/openapi.json: []
        // - Optional-auth content GET list & item: [{"bearerAuth": []}, {}] (second item is JSON object `{}`)
        $topSecurity = $objectDecoded->security ?? null;
        self::assertIsArray($topSecurity);
        self::assertCount(1, $topSecurity);
        self::assertInstanceOf(stdClass::class, $topSecurity[0]);
        self::assertSame([], $topSecurity[0]->bearerAuth ?? null);

        $objPaths = $objectDecoded->paths ?? null;
        self::assertInstanceOf(stdClass::class, $objPaths);
        $openApiPath = $objPaths->{'/api/v1/openapi.json'} ?? null;
        self::assertInstanceOf(stdClass::class, $openApiPath);
        $openApiGet = $openApiPath->get ?? null;
        self::assertInstanceOf(stdClass::class, $openApiGet);
        self::assertSame([], $openApiGet->security ?? null);

        foreach (['/api/v1/content/node/article', '/api/v1/content/node/article/{id}'] as $contentPath) {
            $pathObj = $objPaths->{$contentPath} ?? null;
            self::assertInstanceOf(stdClass::class, $pathObj);
            $getOp = $pathObj->get ?? null;
            self::assertInstanceOf(stdClass::class, $getOp);
            $opSecurity = $getOp->security ?? null;
            self::assertIsArray($opSecurity);
            self::assertCount(2, $opSecurity);
            self::assertInstanceOf(stdClass::class, $opSecurity[0]);
            self::assertSame([], $opSecurity[0]->bearerAuth ?? null);
            self::assertInstanceOf(stdClass::class, $opSecurity[1]);
            self::assertSame([], get_object_vars($opSecurity[1]));
        }

        // 2. Attach `title` (required), `summary` (optional), and `internal_secret` (api_visible: false) -> live HTTP response updates & omits hidden field
        $operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], $ctx));
        $operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'summary', 'type' => 'text'], $ctx));
        $operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'internal_secret', 'type' => 'string'], $ctx));
        $operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], $ctx));
        $operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'summary', 'label' => 'Summary', 'required' => false], $ctx));
        $operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'internal_secret', 'label' => 'Internal Secret', 'required' => true, 'api_visible' => false], $ctx));

        $updatedRes = $httpKernel->handle($psr17->createServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(200, $updatedRes->getStatusCode());
        self::assertSame('application/json', $updatedRes->getHeaderLine('Content-Type'));

        $updated = TestApiHarness::decodeJson($updatedRes);
        self::assertSame('3.1.0', $updated['openapi']);
        self::assertTrue($updated['x-phrame-altered']);

        $securitySchemes = TestApiHarness::arr(TestApiHarness::arr($updated['components'])['securitySchemes']);
        self::assertSame('http', TestApiHarness::arr($securitySchemes['bearerAuth'])['type']);
        self::assertSame('bearer', TestApiHarness::arr($securitySchemes['bearerAuth'])['scheme']);

        $schemas = TestApiHarness::arr(TestApiHarness::arr($updated['components'])['schemas']);
        $articleFields = TestApiHarness::arr($schemas['node--article.Fields']);
        $articleProps = TestApiHarness::arr($articleFields['properties']);
        self::assertArrayHasKey('title', $articleProps);
        self::assertArrayHasKey('summary', $articleProps);
        self::assertArrayNotHasKey('internal_secret', $articleProps);
        self::assertSame(['title'], $articleFields['required']);

        $paths = TestApiHarness::arr($updated['paths']);
        self::assertArrayHasKey('/api/v1/content/node/article', $paths);
        self::assertArrayHasKey('/api/v1/content/node/article/{id}', $paths);
    }

    public function testPrivateOpenApiRequiresBearerTokenAndControllerMapsErrors(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new UserModule(),
            new ApiModule(publicOpenApi: false),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $httpKernel = $container->get(HttpKernel::class);
        $psr17 = $container->get(Psr17Factory::class);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        self::assertInstanceOf(Psr17Factory::class, $psr17);

        $unauth = $httpKernel->handle($psr17->createServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(401, $unauth->getStatusCode());
        self::assertSame('application/problem+json', $unauth->getHeaderLine('Content-Type'));

        // Private OpenAPI ALSO fails closed with 401 when UserModule / BearerAuthMiddleware is omitted
        $standalonePrivateKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new ApiModule(publicOpenApi: false),
        ]);
        $standalonePrivateKernel->boot();
        $standaloneHttp = $standalonePrivateKernel->container()->get(HttpKernel::class);
        self::assertInstanceOf(HttpKernel::class, $standaloneHttp);

        $standaloneUnauth = $standaloneHttp->handle($psr17->createServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(401, $standaloneUnauth->getStatusCode());
        self::assertSame('application/problem+json', $standaloneUnauth->getHeaderLine('Content-Type'));
        self::assertSame('Bearer', $standaloneUnauth->getHeaderLine('WWW-Authenticate'));

        // Authenticated request with actor attribute succeeds on private OpenApiController with private, no-store
        $standaloneAuth = $standaloneHttp->handle(
            $psr17->createServerRequest('GET', '/api/v1/openapi.json')
                ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, TestApiHarness::systemActor('api_reader', ActorType::Human, [])),
        );
        self::assertSame(200, $standaloneAuth->getStatusCode());
        self::assertSame('application/json', $standaloneAuth->getHeaderLine('Content-Type'));
        self::assertSame(ApiResponder::AUTHENTICATED_CACHE_CONTROL, $standaloneAuth->getHeaderLine('Cache-Control'));

        $privateSpec = TestApiHarness::decodeJson($standaloneAuth);
        $privateOpenApiGet = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::arr($privateSpec['paths'])['/api/v1/openapi.json'])['get']);
        self::assertArrayNotHasKey('security', $privateOpenApiGet);
        self::assertArrayHasKey('401', TestApiHarness::arr($privateOpenApiGet['responses']));

        // Direct OpenApiController check: associative schema property named "security" is preserved as an object
        $securityFieldGenerator = new class implements OpenApiGeneratorInterface {
            public function generate(): array
            {
                return [
                    'openapi' => '3.1.0',
                    'components' => [
                        'schemas' => [
                            'Example' => [
                                'type' => 'object',
                                'properties' => [
                                    'security' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                ];
            }
        };
        $responder = new ApiResponder($psr17, $psr17, new ProblemDetailsResponder($psr17, $psr17));
        $securityFieldController = new OpenApiController($securityFieldGenerator, $responder);
        $securityFieldRes = $securityFieldController->show($psr17->createServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(200, $securityFieldRes->getStatusCode());
        $securityFieldDoc = TestApiHarness::decodeJson($securityFieldRes);
        $exampleSchema = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::arr($securityFieldDoc['components'])['schemas'])['Example']);
        self::assertSame(['type' => 'string'], TestApiHarness::arr($exampleSchema['properties'])['security']);

        // Direct OpenApiController failure mapping
        $failingGenerator = new class implements OpenApiGeneratorInterface {
            public function generate(): array
            {
                throw new RuntimeException('Generator failure');
            }
        };
        $controller = new OpenApiController($failingGenerator, $responder);
        $errorRes = $controller->show($psr17->createServerRequest('GET', '/api/v1/openapi.json'));
        self::assertSame(500, $errorRes->getStatusCode());
        self::assertSame('application/problem+json', $errorRes->getHeaderLine('Content-Type'));
    }

    public function testApiRouteProviderRejectsInvalidContainerService(): void
    {
        $badContainer = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                return new stdClass();
            }

            public function has(string $id): bool
            {
                return true;
            }
        };

        $provider = new ApiRouteProvider($badContainer);
        $routes = new RouteCollection();
        $provider->registerRoutes($routes);

        $route = $routes->get('api.openapi');
        self::assertSame(['public' => true], $route->meta);
        $psr17 = new Psr17Factory();
        $handler = $route->handler;
        self::assertIsCallable($handler);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Service "' . OpenApiController::class . '" must be an instance of');
        $handler($psr17->createServerRequest('GET', '/api/v1/openapi.json'));
    }

    public function testApiRouteProviderDerivesAllOptionsPreflightRoutesWithExactAllowHeaders(): void
    {
        $kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new ApiModule(),
        ]);
        $kernel->boot();

        $container = $kernel->container();
        $routeCollection = $container->get(RouteCollection::class);
        $httpKernel = $container->get(HttpKernel::class);
        $psr17 = $container->get(Psr17Factory::class);
        self::assertInstanceOf(RouteCollection::class, $routeCollection);
        self::assertInstanceOf(HttpKernel::class, $httpKernel);
        self::assertInstanceOf(Psr17Factory::class, $psr17);

        $expectedPreflights = [
            'api.cors.preflight.content_collection' => [
                'template' => '/api/v1/content/{entity_type}/{bundle}',
                'requestPath' => '/api/v1/content/node/article',
                'allow' => 'GET, POST',
            ],
            'api.cors.preflight.content_item' => [
                'template' => '/api/v1/content/{entity_type}/{bundle}/{id}',
                'requestPath' => '/api/v1/content/node/article/ent_1',
                'allow' => 'GET, PATCH, DELETE',
            ],
            'api.cors.preflight.content_revisions' => [
                'template' => '/api/v1/content/{entity_type}/{bundle}/{id}/revisions',
                'requestPath' => '/api/v1/content/node/article/ent_1/revisions',
                'allow' => 'GET',
            ],
            'api.cors.preflight.content_transitions' => [
                'template' => '/api/v1/content/{entity_type}/{bundle}/{id}/transitions',
                'requestPath' => '/api/v1/content/node/article/ent_1/transitions',
                'allow' => 'POST',
            ],
            'api.cors.preflight.config_list' => [
                'template' => '/api/v1/config',
                'requestPath' => '/api/v1/config',
                'allow' => 'GET',
            ],
            'api.cors.preflight.config_diff' => [
                'template' => '/api/v1/config/diff',
                'requestPath' => '/api/v1/config/diff',
                'allow' => 'GET',
            ],
            'api.cors.preflight.config_item' => [
                'template' => '/api/v1/config/{name}',
                'requestPath' => '/api/v1/config/system.site',
                'allow' => 'GET, PUT, DELETE',
            ],
            'api.cors.preflight.schema_index' => [
                'template' => '/api/v1/schema',
                'requestPath' => '/api/v1/schema',
                'allow' => 'GET',
            ],
            'api.cors.preflight.schema_entity_type' => [
                'template' => '/api/v1/schema/entities/{entity_type}',
                'requestPath' => '/api/v1/schema/entities/node',
                'allow' => 'GET',
            ],
            'api.cors.preflight.schema_bundle' => [
                'template' => '/api/v1/schema/entities/{entity_type}/{bundle}',
                'requestPath' => '/api/v1/schema/entities/node/article',
                'allow' => 'GET',
            ],
            'api.cors.preflight.openapi' => [
                'template' => '/api/v1/openapi.json',
                'requestPath' => '/api/v1/openapi.json',
                'allow' => 'GET',
            ],
        ];

        foreach ($expectedPreflights as $routeName => $expected) {
            self::assertTrue($routeCollection->has($routeName), sprintf('Missing preflight route "%s".', $routeName));
            $route = $routeCollection->get($routeName);
            self::assertSame(['OPTIONS'], $route->methods, $routeName);
            self::assertSame($expected['template'], $route->path, $routeName);

            $response = $httpKernel->handle($psr17->createServerRequest('OPTIONS', $expected['requestPath']));
            self::assertSame(405, $response->getStatusCode(), $routeName);
            self::assertSame($expected['allow'], $response->getHeaderLine('Allow'), $routeName);
            $problem = TestApiHarness::decodeJson($response);
            self::assertSame(explode(', ', $expected['allow']), $problem['allowed_methods'], $routeName);
            self::assertArrayNotHasKey('allowedMethods', $problem, $routeName);
        }
    }
}
