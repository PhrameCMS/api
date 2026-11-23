<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Http\ContentController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Http\Support\EntityHydrator;
use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Api\Serializer\ResourceSerializer;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\HttpKernel;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ApiResponderTest extends TestCase
{
    public function testDirectControllerWithoutActorReturns401AndPropagatesCorrelationId(): void
    {
        $harness = new TestApiHarness();
        $controller = $harness->kernel->container()->get(ContentController::class);
        self::assertInstanceOf(ContentController::class, $controller);

        $request = $harness->psr17->createServerRequest('GET', '/api/v1/content/node/article')
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, ['entity_type' => 'node', 'bundle' => 'article'])
            ->withHeader('X-Correlation-Id', 'direct-corr-1');

        $response = $controller->list($request);
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        self::assertSame('Bearer', $response->getHeaderLine('WWW-Authenticate'));
        self::assertSame('direct-corr-1', $response->getHeaderLine('X-Correlation-Id'));
    }

    public function testResponderMapsAllDomainAndProtocolExceptions(): void
    {
        $psr17 = new Psr17Factory();
        $responder = new ApiResponder(
            $psr17,
            $psr17,
            new ProblemDetailsResponder($psr17, $psr17, debug: false),
        );
        $request = $psr17->createServerRequest('POST', '/api/v1/test')
            ->withHeader('X-Correlation-Id', 'map-corr');

        $res409Schema = $responder->fromThrowable(new SchemaConflictException('Conflict!'), $request);
        self::assertSame(409, $res409Schema->getStatusCode());
        self::assertSame('map-corr', $res409Schema->getHeaderLine('X-Correlation-Id'));

        $res422Entity = $responder->fromThrowable(new EntityException('Bad field'), $request);
        self::assertSame(422, $res422Entity->getStatusCode());

        $res422Config = $responder->fromThrowable(new ConfigException('Bad config'), $request);
        self::assertSame(422, $res422Config->getStatusCode());

        $res422ConfigValidation = $responder->fromThrowable(
            ConfigValidationException::fromResult('site.settings', ValidationResult::invalid([new ValidationError('name', 'Required')])),
            $request,
        );
        self::assertSame(422, $res422ConfigValidation->getStatusCode());
        self::assertSame('Unprocessable Content', TestApiHarness::decodeJson($res422ConfigValidation)['title']);

        $res500 = $responder->fromThrowable(new RuntimeException('Boom'), $request);
        self::assertSame(500, $res500->getStatusCode());

        // jsonApi preserves custom headers (except overriding content-type)
        $jsonApiRes = $responder->jsonApi(
            new JsonApiDocument(new ResourceObject('node--article', 'ent_1')),
            $request,
            201,
            ['Location' => '/api/v1/content/node/article/ent_1', 'Content-Type' => 'text/plain'],
        );
        self::assertSame(201, $jsonApiRes->getStatusCode());
        self::assertSame('application/vnd.api+json', $jsonApiRes->getHeaderLine('Content-Type'));
        self::assertSame('/api/v1/content/node/article/ent_1', $jsonApiRes->getHeaderLine('Location'));

        // json preserves custom headers and defaults to 200 application/json
        $defaultJsonRes = $responder->json(['ok' => true], $request);
        self::assertSame(200, $defaultJsonRes->getStatusCode());
        self::assertSame('application/json', $defaultJsonRes->getHeaderLine('Content-Type'));

        $jsonRes = $responder->json(
            ['openapi' => '3.1.0'],
            $request,
            201,
            ApiResponder::JSON_CONTENT_TYPE,
            ['X-Spec' => '1', 'Content-Type' => 'text/plain'],
        );
        self::assertSame(201, $jsonRes->getStatusCode());
        self::assertSame('application/json', $jsonRes->getHeaderLine('Content-Type'));
        self::assertSame('1', $jsonRes->getHeaderLine('X-Spec'));
        self::assertSame('map-corr', $jsonRes->getHeaderLine('X-Correlation-Id'));
    }

    public function testExecutionContextAndRouteParamHelpers(): void
    {
        $psr17 = new Psr17Factory();
        $responder = new ApiResponder(
            $psr17,
            $psr17,
            new ProblemDetailsResponder($psr17, $psr17),
        );

        $actor = new class implements ActorInterface {
            public function id(): string
            {
                return 'act_1';
            }

            public function type(): ActorType
            {
                return ActorType::Human;
            }

            public function scopes(): array
            {
                return [];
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

        $readReq = $psr17->createServerRequest('GET', '/api/v1/test')
            ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, $actor)
            ->withHeader('Idempotency-Key', 'ignored-on-read');
        $readCtx = $responder->createExecutionContext($readReq, mutating: false, dryRun: true);
        self::assertInstanceOf(ExecutionContext::class, $readCtx);
        self::assertFalse($readCtx->dryRun);
        self::assertNull($readCtx->idempotencyKey);
        self::assertNotSame('', $readCtx->correlationId);

        $writeReq = $psr17->createServerRequest('POST', '/api/v1/test')
            ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, $actor)
            ->withAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE, 'ctx-corr')
            ->withHeader('Idempotency-Key', '  idem-key-1  ');
        $writeCtx = $responder->createExecutionContext($writeReq, mutating: true, dryRun: true);
        self::assertTrue($writeCtx->dryRun);
        self::assertSame('idem-key-1', $writeCtx->idempotencyKey);
        self::assertSame('ctx-corr', $writeCtx->correlationId);

        try {
            $responder->requireRouteParam($readReq, 'missing');
            self::fail('Expected RouteNotFoundException.');
        } catch (RouteNotFoundException $e) {
            self::assertStringContainsString('missing', $e->getMessage());
        }
    }

    public function testEntityHydratorRejectsMalformedPayloads(): void
    {
        foreach ([
            ['id' => 123],
            [
                'id' => 'e1',
                'entityType' => 'node',
                'bundle' => 'article',
                'revisionId' => 'r1',
                'state' => 'draft',
                'createdAt' => '2026-11-23T12:00:00+00:00',
                'updatedAt' => '2026-11-23T12:00:00+00:00',
                'createdBy' => 'u1',
                'updatedBy' => 'u1',
                'fields' => 'not-an-array',
            ],
            [
                'id' => 'e1',
                'entityType' => 'node',
                'bundle' => 'article',
                'revisionId' => 'r1',
                'state' => 'invalid_state',
                'createdAt' => '2026-11-23T12:00:00+00:00',
                'updatedAt' => '2026-11-23T12:00:00+00:00',
                'createdBy' => 'u1',
                'updatedBy' => 'u1',
                'fields' => [],
            ],
            [
                'id' => 'e1',
                'entityType' => 'node',
                'bundle' => 'article',
                'revisionId' => 'r1',
                'state' => 'draft',
                'createdAt' => 'not-a-date',
                'updatedAt' => '2026-11-23T12:00:00+00:00',
                'createdBy' => 'u1',
                'updatedBy' => 'u1',
                'fields' => [],
            ],
        ] as $badRecord) {
            try {
                EntityHydrator::hydrateRecord($badRecord);
                self::fail('Expected EntityException for record.');
            } catch (EntityException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }

        foreach ([
            ['items' => 'bad', 'total' => 0, 'limit' => 10, 'offset' => 0],
            ['items' => ['bad'], 'total' => 0, 'limit' => 10, 'offset' => 0],
            ['items' => [], 'total' => '0', 'limit' => 10, 'offset' => 0],
        ] as $badPage) {
            try {
                EntityHydrator::hydratePage($badPage);
                self::fail('Expected EntityException for page.');
            } catch (EntityException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testControllerCanBeInstantiatedDirectly(): void
    {
        $harness = new TestApiHarness();
        $psr17 = $harness->psr17;
        $responder = new ApiResponder($psr17, $psr17, new ProblemDetailsResponder($psr17, $psr17));
        $controller = new ContentController($harness->operationBus, new QueryParser(), new ResourceSerializer(), $responder);
        $req = $psr17->createServerRequest('GET', '/')->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, []);
        self::assertSame(401, $controller->list($req)->getStatusCode());

        // Also check HttpException(400) direct mapping
        $res400 = $responder->fromThrowable(new HttpException(400, 'Bad input'), $req);
        self::assertSame(400, $res400->getStatusCode());
    }
}
