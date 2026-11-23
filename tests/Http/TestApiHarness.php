<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Http\ConfigController;
use PhrameCms\Api\Http\ContentController;
use PhrameCms\Api\Http\SchemaController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Api\Serializer\ResourceSerializer;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ContainerBuilderInterface;
use PhrameCms\Core\Contract\ModuleInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\AuditRepositoryInterface;
use PhrameCms\User\Security\AgentTokenManager;
use PhrameCms\User\UserModule;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class TestApiHarness
{
    public Kernel $kernel;
    public HttpKernel $httpKernel;
    public OperationBus $operationBus;
    public AgentTokenManager $tokenManager;
    public AuditRepositoryInterface $auditRepository;
    public Psr17Factory $psr17;

    public function __construct()
    {
        $apiTestModule = new class implements ModuleInterface {
            public function name(): string
            {
                return 'test.api';
            }

            public function dependencies(): array
            {
                return [
                    RoutingModule::NAME,
                    EntityModule::NAME,
                    ConfigModule::NAME,
                    UserModule::NAME,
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
                    static function (ContainerInterface $container): ApiResponder {
                        $responseFactory = $container->get(ResponseFactoryInterface::class);
                        $streamFactory = $container->get(StreamFactoryInterface::class);
                        $problemResponder = $container->get(ProblemDetailsResponder::class);
                        assert($responseFactory instanceof ResponseFactoryInterface);
                        assert($streamFactory instanceof StreamFactoryInterface);
                        assert($problemResponder instanceof ProblemDetailsResponder);

                        return new ApiResponder($responseFactory, $streamFactory, $problemResponder);
                    },
                );

                $builder->singleton(
                    ContentController::class,
                    static function (ContainerInterface $container): ContentController {
                        $bus = $container->get(OperationBus::class);
                        $parser = $container->get(QueryParserInterface::class);
                        $serializer = $container->get(ResourceSerializerInterface::class);
                        $responder = $container->get(ApiResponder::class);
                        assert($bus instanceof OperationBus);
                        assert($parser instanceof QueryParserInterface);
                        assert($serializer instanceof ResourceSerializerInterface);
                        assert($responder instanceof ApiResponder);

                        return new ContentController($bus, $parser, $serializer, $responder);
                    },
                );

                $builder->singleton(
                    ConfigController::class,
                    static function (ContainerInterface $container): ConfigController {
                        $bus = $container->get(OperationBus::class);
                        $parser = $container->get(QueryParserInterface::class);
                        $responder = $container->get(ApiResponder::class);
                        assert($bus instanceof OperationBus);
                        assert($parser instanceof QueryParserInterface);
                        assert($responder instanceof ApiResponder);

                        return new ConfigController($bus, $parser, $responder);
                    },
                );

                $builder->singleton(
                    SchemaController::class,
                    static function (ContainerInterface $container): SchemaController {
                        $bus = $container->get(OperationBus::class);
                        $responder = $container->get(ApiResponder::class);
                        assert($bus instanceof OperationBus);
                        assert($responder instanceof ApiResponder);

                        return new SchemaController($bus, $responder);
                    },
                );

                $builder->singleton(
                    'test.api.route_provider',
                    static function (ContainerInterface $container): RouteProviderInterface {
                        $content = $container->get(ContentController::class);
                        $config = $container->get(ConfigController::class);
                        $schema = $container->get(SchemaController::class);
                        assert($content instanceof ContentController);
                        assert($config instanceof ConfigController);
                        assert($schema instanceof SchemaController);

                        return new class ($content, $config, $schema) implements RouteProviderInterface {
                            public function __construct(
                                private ContentController $content,
                                private ConfigController $config,
                                private SchemaController $schema,
                            ) {}

                            public function registerRoutes(RouteCollection $routes): void
                            {
                                $routes->add(new Route('api.content.list', ['GET'], '/api/v1/content/{entity_type}/{bundle}', $this->content->list(...)));
                                $routes->add(new Route('api.content.create', ['POST'], '/api/v1/content/{entity_type}/{bundle}', $this->content->create(...)));
                                $routes->add(new Route('api.content.get', ['GET'], '/api/v1/content/{entity_type}/{bundle}/{id}', $this->content->get(...)));
                                $routes->add(new Route('api.content.update', ['PATCH'], '/api/v1/content/{entity_type}/{bundle}/{id}', $this->content->update(...)));
                                $routes->add(new Route('api.content.delete', ['DELETE'], '/api/v1/content/{entity_type}/{bundle}/{id}', $this->content->delete(...)));
                                $routes->add(new Route('api.content.revisions', ['GET'], '/api/v1/content/{entity_type}/{bundle}/{id}/revisions', $this->content->revisions(...)));
                                $routes->add(new Route('api.content.transition', ['POST'], '/api/v1/content/{entity_type}/{bundle}/{id}/transitions', $this->content->transition(...)));

                                $routes->add(new Route('api.config.list', ['GET'], '/api/v1/config', $this->config->list(...)));
                                $routes->add(new Route('api.config.diff', ['GET'], '/api/v1/config/diff', $this->config->diff(...)));
                                $routes->add(new Route('api.config.get', ['GET'], '/api/v1/config/{name}', $this->config->get(...)));
                                $routes->add(new Route('api.config.set', ['PUT'], '/api/v1/config/{name}', $this->config->set(...)));
                                $routes->add(new Route('api.config.delete', ['DELETE'], '/api/v1/config/{name}', $this->config->delete(...)));

                                $routes->add(new Route('api.schema.index', ['GET'], '/api/v1/schema', $this->schema->index(...)));
                                $routes->add(new Route('api.schema.entity_type', ['GET'], '/api/v1/schema/entities/{entity_type}', $this->schema->index(...)));
                                $routes->add(new Route('api.schema.bundle', ['GET'], '/api/v1/schema/entities/{entity_type}/{bundle}', $this->schema->show(...)));
                            }
                        };
                    },
                    [RouteProviderInterface::SERVICE_TAG],
                );
            }

            public function boot(ContainerInterface $container): void {}
        };

        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new UserModule(),
            $apiTestModule,
        ]);
        $this->kernel->boot();

        $container = $this->kernel->container();

        $httpKernel = $container->get(HttpKernel::class);
        $operationBus = $container->get(OperationBus::class);
        $tokenManager = $container->get(AgentTokenManager::class);
        $auditRepo = $container->get(AuditRepositoryInterface::class);
        $psr17 = $container->get(Psr17Factory::class);

        assert($httpKernel instanceof HttpKernel);
        assert($operationBus instanceof OperationBus);
        assert($tokenManager instanceof AgentTokenManager);
        assert($auditRepo instanceof AuditRepositoryInterface);
        assert($psr17 instanceof Psr17Factory);

        $this->httpKernel = $httpKernel;
        $this->operationBus = $operationBus;
        $this->tokenManager = $tokenManager;
        $this->auditRepository = $auditRepo;
        $this->psr17 = $psr17;

        // Wire OperationRegistry with the booted operations if needed — already done by EntityModule/ConfigModule/UserModule!
        assert($container->get(OperationRegistry::class) instanceof OperationRegistry);
    }

    /**
     * @param list<string> $scopes
     */
    public function issueToken(string $name, array $scopes): string
    {
        return $this->tokenManager->issue($name, $scopes)->plaintextToken;
    }

    /**
     * @param array<string, mixed>|string|null $body
     * @param array<string, string> $headers
     */
    public function request(
        string $method,
        string $uri,
        ?string $token = null,
        array|string|null $body = null,
        array $headers = [],
    ): ResponseInterface {
        $request = $this->psr17->createServerRequest($method, $uri);

        $queryString = parse_url($uri, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $queryParams);
            $request = $request->withQueryParams($queryParams);
        }

        if ($token !== null) {
            $request = $request->withHeader('Authorization', 'Bearer ' . $token);
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $raw = is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body;
            $request = $request
                ->withHeader('Content-Type', 'application/vnd.api+json')
                ->withBody($this->psr17->createStream($raw));
        }

        return $this->httpKernel->handle($request);
    }

    /**
     * @return array<string, mixed>
     */
    public static function decodeJson(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($decoded));

        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($decoded as $k => $v) {
            $result[(string) $k] = $v;
        }

        return $result;
    }

    /**
     * @return array<array-key, mixed>
     */
    public static function arr(mixed $value): array
    {
        assert(is_array($value));

        return $value;
    }

    public static function str(mixed $value): string
    {
        assert(is_string($value));

        return $value;
    }
}
