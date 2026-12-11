<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Api\ApiModule;
use PhrameCms\Api\Config\CorsConfig;
use PhrameCms\Api\Config\CorsConfigSchemaProvider;
use PhrameCms\Api\Http\CorsMiddleware;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\ConfigModule;
use PhrameCms\Config\Contract\ConfigStorageInterface;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Core\Kernel;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Database\DatabaseModule;
use PhrameCms\Entity\EntityModule;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\RoutingModule;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class CorsMiddlewareTest extends TestCase
{
    public function testCorsConfigSchemaProviderAndValidationRules(): void
    {
        $provider = new CorsConfigSchemaProvider();
        self::assertSame('api.cors', $provider->prefix());

        $schema = $provider->schema();
        self::assertSame('object', $schema['type']);
        self::assertFalse($schema['additionalProperties']);
        self::assertArrayHasKey('allOf', $schema);

        // Wildcard '*' combined with allow_credentials: true MUST be rejected
        $invalidCombo = [
            'allowed_origins' => ['*'],
            'allow_credentials' => true,
        ];
        $validationResult = $provider->validate($invalidCombo);
        self::assertFalse($validationResult->isValid());
        self::assertSame('/allow_credentials', $validationResult->errors[0]->path);

        try {
            CorsConfig::fromArray($invalidCombo);
            self::fail('Expected ConfigValidationException for wildcard origin with allow_credentials: true.');
        } catch (ConfigValidationException $e) {
            self::assertSame('api.cors', $e->configName());
            self::assertStringContainsString('allow_credentials', $e->getMessage());
        }

        // Constructor directly also rejects wildcard + credentials
        try {
            new CorsConfig(allowedOrigins: ['*'], allowCredentials: true);
            self::fail('Expected ConfigValidationException from CorsConfig constructor.');
        } catch (ConfigValidationException $e) {
            self::assertSame('api.cors', $e->configName());
        }

        // Static config in CorsMiddleware rejects wildcard + credentials
        $psr17 = new Psr17Factory();
        try {
            new CorsMiddleware($psr17, config: $invalidCombo);
            self::fail('Expected ConfigValidationException from CorsMiddleware constructor.');
        } catch (ConfigValidationException $e) {
            self::assertSame('api.cors', $e->configName());
        }

        // Other invalid payloads (including '*' + allow_credentials: true and malformed RFC 6454 origins)
        // MUST be rejected by CorsConfig::validateArray, CorsConfig::fromArray, ConfigManager::validate, and PUT /api/v1/config/api.cors
        $harness = new TestApiHarness();
        $configManager = $harness->kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);
        $configWriterToken = $harness->issueToken('cors_writer', ['config.read', 'config.write']);

        $invalidPayloads = [
            $invalidCombo,
            ['unknown_key' => true],
            ['allowed_origins' => 'https://example.com'],
            ['allowed_origins' => ['a' => 'https://example.com']],
            ['allowed_origins' => [123]],
            ['allowed_origins' => ['https://example.com/with-path']],
            ['allowed_origins' => ['https://example.com?query=1']],
            ['allowed_origins' => ['https://example.com#fragment']],
            ['allowed_origins' => ['https://user@example.com']],
            ['allowed_origins' => ["https://example.com\x00"]],
            ['allowed_origins' => ['ftp://example.com']],
            ['allowed_methods' => 'GET'],
            ['allowed_methods' => ['TRACE']],
            ['allowed_headers' => 'Authorization'],
            ['allowed_headers' => ['Bad Header!']],
            ['exposed_headers' => ['Invalid:Header']],
            ['allow_credentials' => 'true'],
            ['max_age' => -1],
            ['max_age' => 86401],
            ['max_age' => '600'],
        ];

        foreach ($invalidPayloads as $payload) {
            self::assertFalse(
                $provider->validate($payload)->isValid(),
                sprintf('Expected CorsConfig::validateArray to reject %s.', json_encode($payload, JSON_THROW_ON_ERROR)),
            );

            try {
                CorsConfig::fromArray($payload);
                self::fail(sprintf('Expected CorsConfig::fromArray to reject %s.', json_encode($payload, JSON_THROW_ON_ERROR)));
            } catch (ConfigValidationException $e) {
                self::assertSame('api.cors', $e->configName());
            }

            try {
                $configManager->validate('api.cors', $payload);
                self::fail(sprintf('Expected ConfigManager::validate to reject %s.', json_encode($payload, JSON_THROW_ON_ERROR)));
            } catch (ConfigValidationException $e) {
                self::assertSame('api.cors', $e->configName());
            }
        }

        // End-to-end HTTP PUT /api/v1/config/api.cors rejects '*' + allow_credentials: true and malformed origins with 422
        foreach ([
            $invalidCombo,
            ['allowed_origins' => ['https://example.com?a=1']],
            ['allowed_origins' => ['https://user@example.com']],
        ] as $httpInvalid) {
            $putRes = $harness->request('PUT', '/api/v1/config/api.cors', $configWriterToken, ['data' => $httpInvalid]);
            self::assertSame(422, $putRes->getStatusCode(), json_encode($httpInvalid, JSON_THROW_ON_ERROR));
            self::assertSame('application/problem+json', $putRes->getHeaderLine('Content-Type'));
        }

        // Valid config with custom non-default lists, IPv6 origin, and boundary max_age passes both
        $valid = [
            'allowed_origins' => ['https://app.example.com', 'http://localhost:3000', 'http://[::1]:3000'],
            'allowed_methods' => ['GET', 'POST', 'PATCH'],
            'allowed_headers' => ['Authorization', 'Content-Type', 'If-None-Match'],
            'exposed_headers' => ['X-Custom-Expose'],
            'allow_credentials' => true,
            'max_age' => 86400,
        ];
        self::assertTrue($provider->validate($valid)->isValid());
        $configManager->validate('api.cors', $valid);

        $parsed = CorsConfig::fromArray($valid);
        self::assertTrue($parsed->isEnabled());
        self::assertSame(['GET', 'POST', 'PATCH'], $parsed->allowedMethods);
        self::assertSame(['X-Custom-Expose'], $parsed->exposedHeaders);
        self::assertSame(86400, $parsed->maxAge);
        self::assertSame('https://app.example.com', $parsed->matchOrigin('https://app.example.com'));
        self::assertSame('http://[::1]:3000', $parsed->matchOrigin('http://[::1]:3000'));
        self::assertNull($parsed->matchOrigin('https://evil.example.com'));
        self::assertNull($parsed->matchOrigin(''));

        // Lower boundary max_age: 0 is valid
        $zeroMaxAge = ['allowed_origins' => ['https://app.example.com'], 'max_age' => 0];
        $configManager->validate('api.cors', $zeroMaxAge);
        self::assertSame(0, CorsConfig::fromArray($zeroMaxAge)->maxAge);

        // Verify custom non-default allowed_methods and exposed_headers flow through CorsMiddleware
        $customMiddleware = new CorsMiddleware($psr17, config: $parsed);
        $noopHandler = new class ($psr17) implements RequestHandlerInterface {
            public function __construct(private readonly Psr17Factory $psr17) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->psr17->createResponse(200);
            }
        };
        $customPreflight = $customMiddleware->process(
            $psr17->createServerRequest('OPTIONS', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://app.example.com')
                ->withHeader('Access-Control-Request-Method', 'POST'),
            $noopHandler,
        );
        self::assertSame('GET, POST, PATCH', $customPreflight->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('86400', $customPreflight->getHeaderLine('Access-Control-Max-Age'));

        $customActual = $customMiddleware->process(
            $psr17->createServerRequest('GET', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://app.example.com'),
            $noopHandler,
        );
        self::assertSame('X-Custom-Expose', $customActual->getHeaderLine('Access-Control-Expose-Headers'));

        // Wildcard without credentials is allowed and returns '*'
        $wildcard = CorsConfig::fromArray(['allowed_origins' => ['*'], 'allow_credentials' => false]);
        self::assertSame('*', $wildcard->matchOrigin('https://any.example.com'));
        self::assertFalse(CorsConfig::disabled()->isEnabled());
    }

    public function testMiddlewareUnitBehaviorPreflightActualVaryMergeAndFailClosed(): void
    {
        $psr17 = new Psr17Factory();
        $nextCalls = 0;
        $downstream = new class ($psr17, $nextCalls) implements RequestHandlerInterface {
            public function __construct(
                private readonly Psr17Factory $psr17,
                private int &$calls,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                ++$this->calls;

                return $this->psr17->createResponse(200)
                    ->withHeader('Vary', 'Authorization, Accept')
                    ->withBody($this->psr17->createStream('{"ok":true}'));
            }
        };

        // 1. Disabled by default (no configManager, no staticConfig) -> zero CORS headers
        $disabledMiddleware = new CorsMiddleware($psr17);
        $resDisabled = $disabledMiddleware->process(
            $psr17->createServerRequest('GET', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://app.example.com'),
            $downstream,
        );
        self::assertSame(200, $resDisabled->getStatusCode());
        self::assertSame('', $resDisabled->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Accept', $resDisabled->getHeaderLine('Vary'));
        self::assertSame(1, $nextCalls);

        // 2. Allowed origin with credentials
        $middleware = new CorsMiddleware(
            responseFactory: $psr17,
            config: [
                'allowed_origins' => ['https://app.example.com'],
                'allowed_methods' => ['GET', 'HEAD', 'OPTIONS'],
                'allowed_headers' => ['Authorization', 'If-None-Match'],
                'exposed_headers' => ['ETag', 'X-Correlation-Id'],
                'allow_credentials' => true,
                'max_age' => 1200,
            ],
        );

        // 2a. OPTIONS preflight returns 204 without calling downstream handler
        $preflightReq = $psr17->createServerRequest('OPTIONS', '/api/v1/content/content/article')
            ->withHeader('Origin', 'https://app.example.com')
            ->withHeader('Access-Control-Request-Method', 'GET');
        $preflightRes = $middleware->process($preflightReq, $downstream);
        self::assertSame(204, $preflightRes->getStatusCode());
        self::assertSame('', (string) $preflightRes->getBody());
        self::assertSame('https://app.example.com', $preflightRes->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('GET, HEAD, OPTIONS', $preflightRes->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Authorization, If-None-Match', $preflightRes->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('1200', $preflightRes->getHeaderLine('Access-Control-Max-Age'));
        self::assertSame('true', $preflightRes->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('Origin', $preflightRes->getHeaderLine('Vary'));
        self::assertSame(1, $nextCalls);

        // 2b. Actual GET request attaches CORS headers and merges Vary: Origin without overwriting
        $actualRes = $middleware->process(
            $psr17->createServerRequest('GET', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://app.example.com'),
            $downstream,
        );
        self::assertSame(200, $actualRes->getStatusCode());
        self::assertSame('https://app.example.com', $actualRes->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('ETag, X-Correlation-Id', $actualRes->getHeaderLine('Access-Control-Expose-Headers'));
        self::assertSame('true', $actualRes->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('Authorization, Accept, Origin', $actualRes->getHeaderLine('Vary'));
        self::assertSame(2, $nextCalls);

        // 2c. Disallowed origin receives zero Access-Control-Allow-Origin, but STILL merges Vary: Origin to prevent shared-cache poisoning
        $disallowedRes = $middleware->process(
            $psr17->createServerRequest('GET', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://evil.example.com'),
            $downstream,
        );
        self::assertSame(200, $disallowedRes->getStatusCode());
        self::assertSame('', $disallowedRes->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('', $disallowedRes->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('Authorization, Accept, Origin', $disallowedRes->getHeaderLine('Vary'));
        self::assertSame(3, $nextCalls);

        // 2d. Missing Origin or multiple Origin headers -> no CORS headers, but STILL merges Vary: Origin when CORS is enabled
        $noOriginRes = $middleware->process(
            $psr17->createServerRequest('GET', '/api/v1/content/content/article'),
            $downstream,
        );
        self::assertSame('', $noOriginRes->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Accept, Origin', $noOriginRes->getHeaderLine('Vary'));

        $multiOriginRes = $middleware->process(
            $psr17->createServerRequest('GET', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://app.example.com')
                ->withAddedHeader('Origin', 'https://other.example.com'),
            $downstream,
        );
        self::assertSame('', $multiOriginRes->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Accept, Origin', $multiOriginRes->getHeaderLine('Vary'));

        // 2e. Non-/api/v1/ path (e.g. /admin/*) never receives API CORS headers
        $adminRes = $middleware->process(
            $psr17->createServerRequest('GET', '/admin/dashboard')
                ->withHeader('Origin', 'https://app.example.com'),
            $downstream,
        );
        self::assertSame('', $adminRes->getHeaderLine('Access-Control-Allow-Origin'));

        // 2f. OPTIONS without Access-Control-Request-Method is not short-circuited as preflight
        $nonPreflightOptions = $middleware->process(
            $psr17->createServerRequest('OPTIONS', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://app.example.com'),
            $downstream,
        );
        self::assertSame(200, $nonPreflightOptions->getStatusCode());
        self::assertSame('https://app.example.com', $nonPreflightOptions->getHeaderLine('Access-Control-Allow-Origin'));

        // 3. Wildcard config with allow_credentials: false emits '*' and omits Access-Control-Allow-Credentials
        $wildcardMiddleware = new CorsMiddleware(
            responseFactory: $psr17,
            config: ['allowed_origins' => ['*'], 'allow_credentials' => false],
        );
        $wildcardPreflight = $wildcardMiddleware->process(
            $psr17->createServerRequest('OPTIONS', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://public.example.org')
                ->withHeader('Access-Control-Request-Method', 'GET'),
            $downstream,
        );
        self::assertSame(204, $wildcardPreflight->getStatusCode());
        self::assertSame('*', $wildcardPreflight->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('', $wildcardPreflight->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('600', $wildcardPreflight->getHeaderLine('Access-Control-Max-Age'));
        self::assertSame('GET, HEAD, OPTIONS', $wildcardPreflight->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Authorization, Content-Type, Accept, If-None-Match, X-Correlation-Id', $wildcardPreflight->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('Origin', $wildcardPreflight->getHeaderLine('Vary'));

        // 4. Invalid stored api.cors ('*' + allow_credentials: true) fails closed at runtime
        $harness = new TestApiHarness();
        $configManager = $harness->kernel->container()->get(ConfigManager::class);
        $configStorage = $harness->kernel->container()->get(ConfigStorageInterface::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);
        self::assertInstanceOf(ConfigStorageInterface::class, $configStorage);
        $configStorage->write('api.cors', ['allowed_origins' => ['*'], 'allow_credentials' => true]);

        $dynamicMiddleware = new CorsMiddleware($psr17, $configManager);
        $failClosedRes = $dynamicMiddleware->process(
            $psr17->createServerRequest('GET', '/api/v1/content/content/article')
                ->withHeader('Origin', 'https://app.example.com'),
            $downstream,
        );
        self::assertSame(200, $failClosedRes->getStatusCode());
        self::assertSame('', $failClosedRes->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('', $failClosedRes->getHeaderLine('Access-Control-Allow-Credentials'));
    }

    public function testEndToEndHttpKernelCorsPreflightActualAndDefaults(): void
    {
        $harness = new TestApiHarness();
        $container = $harness->kernel->container();
        $configManager = $container->get(ConfigManager::class);
        $roles = $container->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);

        // Seed article bundle + published article + grant anonymous read_published
        $ctx = new ExecutionContext(TestApiHarness::systemActor(), 'seed-cors');
        $harness->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'content', 'label' => 'Content'], $ctx));
        $harness->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article'], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'content', 'name' => 'title', 'type' => 'string'], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], $ctx));
        $harness->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'content',
            'bundle' => 'article',
            'id' => 'art_cors_1',
            'state' => 'published',
            'fields' => ['title' => 'Public CORS Article'],
        ], $ctx));

        $roles->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            label: 'Anonymous',
            permissions: ['entity.content.article.read_published'],
        ));

        // 1. Default (api.cors absent): zero CORS headers on GET and preflight OPTIONS does not return 204
        $defaultGet = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'Origin' => 'https://frontend.example.com',
        ]);
        self::assertSame(200, $defaultGet->getStatusCode());
        self::assertSame('', $defaultGet->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Accept', $defaultGet->getHeaderLine('Vary'));

        $defaultPreflight = $harness->request('OPTIONS', '/api/v1/content/content/article', headers: [
            'Origin' => 'https://frontend.example.com',
            'Access-Control-Request-Method' => 'GET',
        ]);
        self::assertSame(401, $defaultPreflight->getStatusCode());
        self::assertSame('', $defaultPreflight->getHeaderLine('Access-Control-Allow-Origin'));

        // 2. Enable api.cors dynamically via ConfigManager
        $configManager->set('api.cors', [
            'allowed_origins' => ['https://frontend.example.com'],
            'allowed_methods' => ['GET', 'HEAD', 'OPTIONS'],
            'allowed_headers' => ['Authorization', 'Content-Type', 'Accept', 'If-None-Match', 'X-Correlation-Id'],
            'exposed_headers' => ['ETag', 'X-Correlation-Id'],
            'allow_credentials' => false,
            'max_age' => 600,
        ]);

        // 2a. Allowed origin OPTIONS preflight returns 204 WITHOUT requiring Bearer auth!
        $allowedPreflight = $harness->request('OPTIONS', '/api/v1/content/content/article', headers: [
            'Origin' => 'https://frontend.example.com',
            'Access-Control-Request-Method' => 'GET',
        ]);
        self::assertSame(204, $allowedPreflight->getStatusCode());
        self::assertSame('', (string) $allowedPreflight->getBody());
        self::assertSame('https://frontend.example.com', $allowedPreflight->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('GET, HEAD, OPTIONS', $allowedPreflight->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Authorization, Content-Type, Accept, If-None-Match, X-Correlation-Id', $allowedPreflight->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('600', $allowedPreflight->getHeaderLine('Access-Control-Max-Age'));
        self::assertSame('', $allowedPreflight->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('Origin', $allowedPreflight->getHeaderLine('Vary'));

        // 2b. Disallowed origin OPTIONS preflight returns 401 with zero CORS headers
        $disallowedPreflight = $harness->request('OPTIONS', '/api/v1/content/content/article', headers: [
            'Origin' => 'https://evil.example.com',
            'Access-Control-Request-Method' => 'GET',
        ]);
        self::assertSame(401, $disallowedPreflight->getStatusCode());
        self::assertSame('', $disallowedPreflight->getHeaderLine('Access-Control-Allow-Origin'));

        // 2c. Allowed origin GET merges Vary: Origin with Authorization, Accept and exposes ETag
        $allowedGet = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'Origin' => 'https://frontend.example.com',
        ]);
        self::assertSame(200, $allowedGet->getStatusCode());
        self::assertSame('https://frontend.example.com', $allowedGet->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('ETag, X-Correlation-Id', $allowedGet->getHeaderLine('Access-Control-Expose-Headers'));
        self::assertSame('Authorization, Accept, Origin', $allowedGet->getHeaderLine('Vary'));
        $etag = $allowedGet->getHeaderLine('ETag');
        self::assertNotSame('', $etag);

        // 2d. Conditional 304 Not Modified also includes CORS headers and merged Vary (including without Origin & disallowed Origin)
        $conditionalGet = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'Origin' => 'https://frontend.example.com',
            'If-None-Match' => $etag,
        ]);
        self::assertSame(304, $conditionalGet->getStatusCode());
        self::assertSame('https://frontend.example.com', $conditionalGet->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Accept, Origin', $conditionalGet->getHeaderLine('Vary'));

        $noOrigin304 = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'If-None-Match' => $etag,
        ]);
        self::assertSame(304, $noOrigin304->getStatusCode());
        self::assertSame('', $noOrigin304->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Accept, Origin', $noOrigin304->getHeaderLine('Vary'));

        $disallowedOrigin304 = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'Origin' => 'https://evil.example.com',
            'If-None-Match' => $etag,
        ]);
        self::assertSame(304, $disallowedOrigin304->getStatusCode());
        self::assertSame('', $disallowedOrigin304->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('Authorization, Accept, Origin', $disallowedOrigin304->getHeaderLine('Vary'));

        // 2e. Unknown /api/v1/* path STILL returns 404 Not Found (preflight routes do not mask 404s)
        $unknown = $harness->request('GET', '/api/v1/does-not-exist', headers: [
            'Origin' => 'https://frontend.example.com',
        ]);
        self::assertSame(404, $unknown->getStatusCode());

        // 3. Standalone kernel (without UserModule): OPTIONS without CORS enabled returns 405 + exact Allow on all 11 routes
        $standaloneKernel = new Kernel([
            new DatabaseModule('memory'),
            new ConfigModule(),
            new RoutingModule(),
            new EntityModule(),
            new ApiModule(),
        ]);
        $standaloneKernel->boot();
        $standaloneHttp = $standaloneKernel->container()->get(HttpKernel::class);
        $psr17 = $standaloneKernel->container()->get(Psr17Factory::class);
        self::assertInstanceOf(HttpKernel::class, $standaloneHttp);
        self::assertInstanceOf(Psr17Factory::class, $psr17);

        $expectedPreflightRoutes = [
            '/api/v1/content/content/article' => 'GET, POST',
            '/api/v1/content/content/article/art_1' => 'GET, PATCH, DELETE',
            '/api/v1/content/content/article/art_1/revisions' => 'GET',
            '/api/v1/content/content/article/art_1/transitions' => 'POST',
            '/api/v1/config' => 'GET',
            '/api/v1/config/diff' => 'GET',
            '/api/v1/config/site.settings' => 'GET, PUT, DELETE',
            '/api/v1/schema' => 'GET',
            '/api/v1/schema/entities/content' => 'GET',
            '/api/v1/schema/entities/content/article' => 'GET',
            '/api/v1/openapi.json' => 'GET',
        ];
        foreach ($expectedPreflightRoutes as $path => $expectedAllow) {
            $standaloneOptions = $standaloneHttp->handle($psr17->createServerRequest('OPTIONS', $path));
            self::assertSame(405, $standaloneOptions->getStatusCode(), $path);
            self::assertSame($expectedAllow, $standaloneOptions->getHeaderLine('Allow'), $path);
        }
    }
}
