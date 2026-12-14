<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Api\ApiModule;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Database\Schema\SchemaInstallRunner;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\AuditRepositoryInterface;
use PhrameCms\User\Security\AgentTokenManager;
use PhrameCms\User\UserModule;
use Psr\Http\Message\ResponseInterface;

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
        $this->kernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new UserModule(),
            new ApiModule(),
        ]);
        $this->kernel->boot();

        $container = $this->kernel->container();

        $schemaRunner = $container->get(SchemaInstallRunner::class);
        assert($schemaRunner instanceof SchemaInstallRunner);
        $schemaRunner->installAll();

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

    /**
     * @param list<string> $scopes
     */
    public static function systemActor(
        string $id = 'system_seed',
        ActorType $type = ActorType::Agent,
        array $scopes = ['*'],
    ): ActorInterface {
        return new readonly class ($id, $type, $scopes) implements ActorInterface {
            /**
             * @param list<string> $scopes
             */
            public function __construct(
                private string $id,
                private ActorType $type,
                private array $scopes,
            ) {}

            public function id(): string
            {
                return $this->id;
            }

            public function type(): ActorType
            {
                return $this->type;
            }

            public function scopes(): array
            {
                return $this->scopes;
            }

            public function onBehalfOf(): ?string
            {
                return null;
            }

            public function sessionId(): ?string
            {
                return null;
            }
        };
    }
}
