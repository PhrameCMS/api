<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use InvalidArgumentException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Http\ContentController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Http\Support\EntityHydrator;
use PhrameCms\Api\Http\Support\VaryHeader;
use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Api\Serializer\ResourceSerializer;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Exception\SnapshotNotFoundException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\ActorType;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Entity\Exception\UnknownFieldTypeException;
use PhrameCms\Entity\Model\EntityReferenceUsage;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\Http\ProblemType;
use PhrameCms\Routing\HttpKernel;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ApiResponderTest extends TestCase
{
    public function testProblemTypeConstantsReferenceCanonicalRoutingProblemTypes(): void
    {
        self::assertSame(ProblemType::UNAUTHORIZED, ApiResponder::UNAUTHORIZED_TYPE);
        self::assertSame('https://phramecms.org/problems/unauthorized', ApiResponder::UNAUTHORIZED_TYPE);
        self::assertSame(ProblemType::NOT_FOUND, ApiResponder::NOT_FOUND_TYPE);
        self::assertSame('https://phramecms.org/problems/not-found', ApiResponder::NOT_FOUND_TYPE);
    }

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
        $unauthJson = TestApiHarness::decodeJson($response);
        self::assertSame(ApiResponder::UNAUTHORIZED_TYPE, $unauthJson['type']);
        self::assertSame('Unauthorized', $unauthJson['title']);
        self::assertSame(401, $unauthJson['status']);
        self::assertSame('Authentication required.', $unauthJson['detail']);

        // 401 HttpException with empty message falls back to 'Authentication required.' and preserves headers
        $responder = new ApiResponder(
            $harness->psr17,
            $harness->psr17,
            new ProblemDetailsResponder($harness->psr17, $harness->psr17, debug: false),
        );
        $empty401 = $responder->fromThrowable(new HttpException(401, '', ['WWW-Authenticate' => 'Bearer realm="api"']), $request);
        self::assertSame(401, $empty401->getStatusCode());
        self::assertSame('Bearer realm="api"', $empty401->getHeaderLine('WWW-Authenticate'));
        $empty401Json = TestApiHarness::decodeJson($empty401);
        self::assertSame(ApiResponder::UNAUTHORIZED_TYPE, $empty401Json['type']);
        self::assertSame('Authentication required.', $empty401Json['detail']);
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
            ConfigValidationException::fromResult('site.settings', ValidationResult::invalid([new ValidationError('name', 'Required', 'required')])),
            $request,
        );
        self::assertSame(422, $res422ConfigValidation->getStatusCode());
        $cfgValJson = TestApiHarness::decodeJson($res422ConfigValidation);
        self::assertSame('Unprocessable Content', $cfgValJson['title']);
        $cfgValErrors = TestApiHarness::arr($cfgValJson['errors']);
        self::assertCount(1, $cfgValErrors);
        self::assertSame('name', TestApiHarness::arr($cfgValErrors[0])['path']);
        self::assertSame('required', TestApiHarness::arr($cfgValErrors[0])['keyword']);
        self::assertSame(['name' => ['Required']], $cfgValJson['errors_by_path']);
        self::assertArrayNotHasKey('errorsByPath', $cfgValJson);

        $res500 = $responder->fromThrowable(new RuntimeException('Boom'), $request);
        self::assertSame(500, $res500->getStatusCode());

        // jsonApi preserves custom headers (except overriding content-type) and emits Cache-Control: private, no-store when authenticated
        $jsonApiRes = $responder->jsonApi(
            new JsonApiDocument(new ResourceObject('node--article', 'ent_1')),
            $request,
            201,
            ['Location' => '/api/v1/content/node/article/ent_1', 'Content-Type' => 'text/plain'],
        );
        self::assertSame(201, $jsonApiRes->getStatusCode());
        self::assertSame('application/vnd.api+json', $jsonApiRes->getHeaderLine('Content-Type'));
        self::assertSame('/api/v1/content/node/article/ent_1', $jsonApiRes->getHeaderLine('Location'));
        self::assertSame('private, no-store', $jsonApiRes->getHeaderLine('Cache-Control'));

        // Explicit Cache-Control override (case-insensitive) is preserved; anonymous jsonApi does not force private, no-store
        $customCacheRes = $responder->jsonApi(
            new JsonApiDocument(new ResourceObject('node--article', 'ent_1')),
            $request,
            200,
            ['cache-control' => 'no-cache'],
        );
        self::assertSame('no-cache', $customCacheRes->getHeaderLine('Cache-Control'));

        $anonJsonApiRes = $responder->jsonApi(
            new JsonApiDocument(new ResourceObject('node--article', 'ent_1')),
            $request->withAttribute(ApiResponder::ANONYMOUS_ATTRIBUTE, true),
        );
        self::assertSame('', $anonJsonApiRes->getHeaderLine('Cache-Control'));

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

        $actor = TestApiHarness::systemActor('act_1', ActorType::Human, []);

        $readReq = $psr17->createServerRequest('GET', '/api/v1/test')
            ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, $actor)
            ->withHeader('Idempotency-Key', 'ignored-on-read');
        $readCtx = $responder->createExecutionContext($readReq, mutating: false, dryRun: true);
        self::assertInstanceOf(ExecutionContext::class, $readCtx);
        self::assertFalse($readCtx->dryRun);
        self::assertNull($readCtx->idempotencyKey);
        self::assertMatchesRegularExpression(
            '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/',
            $readCtx->correlationId,
        );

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
                'entity_type' => 'node',
                'bundle' => 'article',
                'revision_id' => 'r1',
                'state' => 'draft',
                'created_at' => '2026-11-23T12:00:00+00:00',
                'updated_at' => '2026-11-23T12:00:00+00:00',
                'created_by' => 'u1',
                'updated_by' => 'u1',
                'fields' => 'not-an-array',
            ],
            [
                'id' => 'e1',
                'entity_type' => 'node',
                'bundle' => 'article',
                'revision_id' => 'r1',
                'state' => 'invalid_state',
                'created_at' => '2026-11-23T12:00:00+00:00',
                'updated_at' => '2026-11-23T12:00:00+00:00',
                'created_by' => 'u1',
                'updated_by' => 'u1',
                'fields' => [],
            ],
            [
                'id' => 'e1',
                'entity_type' => 'node',
                'bundle' => 'article',
                'revision_id' => 'r1',
                'state' => 'draft',
                'created_at' => 'not-a-date',
                'updated_at' => '2026-11-23T12:00:00+00:00',
                'created_by' => 'u1',
                'updated_by' => 'u1',
                'fields' => [],
            ],
        ] as $badRecord) {
            try {
                EntityHydrator::hydrateRecord($badRecord);
                self::fail('Expected RuntimeException for record.');
            } catch (RuntimeException $e) {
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
                self::fail('Expected RuntimeException for page.');
            } catch (RuntimeException $e) {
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

    public function testResponderMapsEntityReferencedExceptionTo409AndPreservesOtherEntityExceptionsAs422(): void
    {
        $psr17 = new Psr17Factory();
        $responder = new ApiResponder(
            $psr17,
            $psr17,
            new ProblemDetailsResponder($psr17, $psr17, debug: false),
        );
        $request = $psr17->createServerRequest('DELETE', '/api/v1/content/media/image/media_1')
            ->withHeader('X-Correlation-Id', 'ref-corr-1');

        $referencedException = EntityReferencedException::forTarget(
            targetId: 'media_1',
            referenceCount: 2,
            references: [
                new EntityReferenceUsage(
                    sourceId: 'art_1',
                    sourceEntityType: 'node',
                    sourceBundle: 'article',
                    sourceDisplayLabel: 'Hero Article',
                    sourceState: WorkflowState::Published,
                    fieldName: 'hero_image',
                ),
            ],
        );

        $res409Ref = $responder->fromThrowable($referencedException, $request);
        self::assertSame(409, $res409Ref->getStatusCode());
        self::assertSame('application/problem+json', $res409Ref->getHeaderLine('Content-Type'));
        self::assertSame('ref-corr-1', $res409Ref->getHeaderLine('X-Correlation-Id'));
        $refJson = TestApiHarness::decodeJson($res409Ref);
        self::assertSame('about:blank', $refJson['type']);
        self::assertSame('Conflict', $refJson['title']);
        self::assertSame(409, $refJson['status']);
        self::assertSame($referencedException->getMessage(), $refJson['detail']);
        self::assertSame('/api/v1/content/media/image/media_1', $refJson['instance']);
        self::assertArrayNotHasKey('errors', $refJson);

        // EntityReferencedException without sample references also maps to 409
        $res409RefNoSamples = $responder->fromThrowable(
            EntityReferencedException::forTarget('media_2', 1),
            $request,
        );
        self::assertSame(409, $res409RefNoSamples->getStatusCode());
        $refNoSamplesJson = TestApiHarness::decodeJson($res409RefNoSamples);
        self::assertSame('Conflict', $refNoSamplesJson['title']);
        self::assertSame('Cannot delete entity "media_2": still referenced by 1 entity(ies).', $refNoSamplesJson['detail']);

        // Existing 409 mappings remain intact
        $res409AlreadyExists = $responder->fromThrowable(new EntityException('Entity "dup_1" already exists.'), $request);
        self::assertSame(409, $res409AlreadyExists->getStatusCode());
        self::assertSame('Conflict', TestApiHarness::decodeJson($res409AlreadyExists)['title']);

        // Non-anchored or filter-operator messages containing "already exists" MUST remain 422
        foreach ([
            'Unsupported filter operator "already exists" on field "title".',
            'Prefix Entity "dup_1" already exists.',
            'Entity "dup_1" already exists. Suffix',
            "Entity \"dup_1\" already exists.\n",
        ] as $nonDuplicateMessage) {
            $res422NonDuplicate = $responder->fromThrowable(new EntityException($nonDuplicateMessage), $request);
            self::assertSame(422, $res422NonDuplicate->getStatusCode(), $nonDuplicateMessage);
            $nonDuplicateJson = TestApiHarness::decodeJson($res422NonDuplicate);
            self::assertSame('Unprocessable Content', $nonDuplicateJson['title'], $nonDuplicateMessage);
        }

        $res409Schema = $responder->fromThrowable(new SchemaConflictException('Schema conflict.'), $request);
        self::assertSame(409, $res409Schema->getStatusCode());
        self::assertSame('Conflict', TestApiHarness::decodeJson($res409Schema)['title']);

        // Other EntityException subclasses/cases remain 422 RFC 9457 validation errors
        $res422Generic = $responder->fromThrowable(new EntityException('Invalid entity state.'), $request);
        self::assertSame(422, $res422Generic->getStatusCode());
        $genericJson = TestApiHarness::decodeJson($res422Generic);
        self::assertSame(ProblemType::VALIDATION_ERROR, $genericJson['type']);
        self::assertSame('Unprocessable Content', $genericJson['title']);
        self::assertSame(422, $genericJson['status']);
        $genericErrors = TestApiHarness::arr($genericJson['errors']);
        self::assertCount(1, $genericErrors);
        self::assertSame('Invalid entity state.', TestApiHarness::arr($genericErrors[0])['message']);
        self::assertSame('entity', TestApiHarness::arr($genericErrors[0])['keyword']);

        $res422UnknownField = $responder->fromThrowable(
            UnknownFieldTypeException::forType('mystery', availableTypes: ['string']),
            $request,
        );
        self::assertSame(422, $res422UnknownField->getStatusCode());
        $unknownFieldJson = TestApiHarness::decodeJson($res422UnknownField);
        self::assertSame(ProblemType::VALIDATION_ERROR, $unknownFieldJson['type']);
        self::assertSame('Unprocessable Content', $unknownFieldJson['title']);
        self::assertStringContainsString('mystery', TestApiHarness::str($unknownFieldJson['detail']));

        $res422Transition = $responder->fromThrowable(
            InvalidWorkflowTransitionException::between(WorkflowState::Archived, WorkflowState::Published),
            $request,
        );
        self::assertSame(422, $res422Transition->getStatusCode());
        $transitionJson = TestApiHarness::decodeJson($res422Transition);
        $transitionErrors = TestApiHarness::arr($transitionJson['errors']);
        self::assertCount(1, $transitionErrors);
        self::assertSame('state', TestApiHarness::arr($transitionErrors[0])['path']);
        self::assertSame('transition', TestApiHarness::arr($transitionErrors[0])['keyword']);

        $res404NotFound = $responder->fromThrowable(EntityNotFoundException::forId('missing_1'), $request);
        self::assertSame(404, $res404NotFound->getStatusCode());
        $notFoundJson = TestApiHarness::decodeJson($res404NotFound);
        self::assertSame(ProblemType::NOT_FOUND, $notFoundJson['type']);
        self::assertSame('/api/v1/content/media/image/media_1', $notFoundJson['instance']);

        // Empty EntityNotFoundException and SnapshotNotFoundException messages fall back to 'Resource not found.'
        foreach ([
            'empty entity not found' => new EntityNotFoundException(''),
            'empty snapshot not found' => new SnapshotNotFoundException(''),
        ] as $label => $emptyNotFoundException) {
            $resEmpty404 = $responder->fromThrowable($emptyNotFoundException, $request);
            self::assertSame(404, $resEmpty404->getStatusCode(), $label);
            $empty404Json = TestApiHarness::decodeJson($resEmpty404);
            self::assertSame(ApiResponder::NOT_FOUND_TYPE, $empty404Json['type'], $label);
            self::assertSame('Not Found', $empty404Json['title'], $label);
            self::assertSame('Resource not found.', $empty404Json['detail'], $label);
            self::assertSame('/api/v1/content/media/image/media_1', $empty404Json['instance'], $label);
        }

        // Direct notFound() and 401 include instance when path is non-empty, omit instance when URI path is empty
        $directNotFound = $responder->notFound('Config missing.', $request);
        self::assertSame(404, $directNotFound->getStatusCode());
        $directNotFoundJson = TestApiHarness::decodeJson($directNotFound);
        self::assertSame(ProblemType::NOT_FOUND, $directNotFoundJson['type']);
        self::assertSame('/api/v1/content/media/image/media_1', $directNotFoundJson['instance']);

        $res401WithInstance = $responder->fromThrowable(new HttpException(401, 'Auth needed.'), $request);
        self::assertSame(401, $res401WithInstance->getStatusCode());
        self::assertSame('/api/v1/content/media/image/media_1', TestApiHarness::decodeJson($res401WithInstance)['instance']);

        $emptyPathRequest = $psr17->createServerRequest('GET', '');
        $res401EmptyPath = $responder->fromThrowable(new HttpException(401, 'Auth needed.'), $emptyPathRequest);
        self::assertSame(401, $res401EmptyPath->getStatusCode());
        self::assertArrayNotHasKey('instance', TestApiHarness::decodeJson($res401EmptyPath));

        $res404EmptyPath = $responder->fromThrowable(new EntityNotFoundException('Gone.'), $emptyPathRequest);
        self::assertSame(404, $res404EmptyPath->getStatusCode());
        self::assertArrayNotHasKey('instance', TestApiHarness::decodeJson($res404EmptyPath));

        $directNotFoundEmptyPath = $responder->notFound('Gone.', $emptyPathRequest);
        self::assertSame(404, $directNotFoundEmptyPath->getStatusCode());
        self::assertArrayNotHasKey('instance', TestApiHarness::decodeJson($directNotFoundEmptyPath));
    }

    public function testAnonymousDetectionCacheableJsonApiAndVaryHeaderMerge(): void
    {
        $psr17 = new Psr17Factory();
        $responder = new ApiResponder($psr17, $psr17, new ProblemDetailsResponder($psr17, $psr17), publicCacheMaxAge: 120);

        $baseReq = $psr17->createServerRequest('GET', '/api/v1/content/content/article')
            ->withHeader('X-Correlation-Id', 'cache-corr-1');
        self::assertFalse($responder->isAnonymousRequest($baseReq));
        self::assertFalse($responder->isAnonymousRequest($baseReq->withAttribute(ApiResponder::ANONYMOUS_ATTRIBUTE, false)));
        self::assertFalse($responder->isAnonymousRequest($baseReq->withAttribute(ApiResponder::ANONYMOUS_ATTRIBUTE, 'true')));

        $anonReq = $baseReq->withAttribute(ApiResponder::ANONYMOUS_ATTRIBUTE, true);
        self::assertTrue($responder->isAnonymousRequest($anonReq));

        $doc = new JsonApiDocument(new ResourceObject('content--article', 'art_1', ['title' => 'Hello']));

        // Authenticated request gets Cache-Control: private, no-store, Vary, and NO ETag
        $authRes = $responder->cacheableJsonApi($doc, $baseReq);
        self::assertSame(200, $authRes->getStatusCode());
        self::assertSame('private, no-store', $authRes->getHeaderLine('Cache-Control'));
        self::assertSame('Authorization, Accept', $authRes->getHeaderLine('Vary'));
        self::assertSame('', $authRes->getHeaderLine('ETag'));

        // Anonymous request gets ETag, public max-age=120, Vary, and preserves custom headers
        $anonRes = $responder->cacheableJsonApi($doc, $anonReq, 200, [
            'X-Custom' => 'kept',
            'ETag' => '"ignored-override"',
            'Cache-Control' => 'ignored-override',
            'Content-Type' => 'text/plain',
        ]);
        self::assertSame(200, $anonRes->getStatusCode());
        self::assertSame('application/vnd.api+json', $anonRes->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=120', $anonRes->getHeaderLine('Cache-Control'));
        self::assertSame('Authorization, Accept', $anonRes->getHeaderLine('Vary'));
        self::assertSame('kept', $anonRes->getHeaderLine('X-Custom'));
        self::assertSame('cache-corr-1', $anonRes->getHeaderLine('X-Correlation-Id'));
        $etag = $anonRes->getHeaderLine('ETag');
        self::assertMatchesRegularExpression('/\A"[0-9a-f]{64}"\z/', $etag);

        // Per-call maxAge override works
        $customAgeRes = $responder->cacheableJsonApi($doc, $anonReq, 200, [], publicMaxAge: 0);
        self::assertSame('public, max-age=0', $customAgeRes->getHeaderLine('Cache-Control'));

        // Constructor boundary publicCacheMaxAge: 0 is valid
        $zeroAgeResponder = new ApiResponder($psr17, $psr17, new ProblemDetailsResponder($psr17, $psr17), publicCacheMaxAge: 0);
        self::assertSame('public, max-age=0', $zeroAgeResponder->cacheableJsonApi($doc, $anonReq)->getHeaderLine('Cache-Control'));

        // If-None-Match: exact, weak, comma-list, and wildcard -> 304 Not Modified with empty body & no Content-Type
        foreach ([
            $etag,
            'W/' . $etag,
            '"other", ' . $etag . ', "another"',
            '*',
        ] as $inm) {
            $res304 = $responder->cacheableJsonApi(
                $doc,
                $anonReq->withHeader('If-None-Match', $inm),
                200,
                ['Content-Type' => 'text/plain', 'ETag' => '"ignored"', 'Cache-Control' => 'ignored', 'X-Custom' => 'kept-304'],
            );
            self::assertSame(304, $res304->getStatusCode(), sprintf('Expected 304 for If-None-Match: %s', $inm));
            self::assertSame('', (string) $res304->getBody());
            self::assertSame('', $res304->getHeaderLine('Content-Type'));
            self::assertSame($etag, $res304->getHeaderLine('ETag'));
            self::assertSame('public, max-age=120', $res304->getHeaderLine('Cache-Control'));
            self::assertSame('Authorization, Accept', $res304->getHeaderLine('Vary'));
            self::assertSame('kept-304', $res304->getHeaderLine('X-Custom'));
            self::assertSame('cache-corr-1', $res304->getHeaderLine('X-Correlation-Id'));
        }

        // Non-matching If-None-Match (including quoted ETag containing ",*,") -> 200 OK
        foreach ([
            '"different", ',
            '"a,*,b"',
            'W/"a,*,b"',
        ] as $nonMatchingInm) {
            $missRes = $responder->cacheableJsonApi($doc, $anonReq->withHeader('If-None-Match', $nonMatchingInm));
            self::assertSame(200, $missRes->getStatusCode(), sprintf('Expected 200 for If-None-Match: %s', $nonMatchingInm));
        }

        // Comma inside a quoted ETag followed by real matching ETag still returns 304
        $quotedCommaMatch = $responder->cacheableJsonApi(
            $doc,
            $anonReq->withHeader('If-None-Match', '"a,b", ' . $etag),
        );
        self::assertSame(304, $quotedCommaMatch->getStatusCode());

        // VaryHeader::merge deduplicates case-insensitively and preserves order
        $varyBase = $psr17->createResponse(200)->withHeader('Vary', 'Authorization, Accept');
        $varyMerged = VaryHeader::merge($varyBase, ['accept', 'Origin', '  ', 'origin']);
        self::assertSame('Authorization, Accept, Origin', $varyMerged->getHeaderLine('Vary'));

        $varyEmpty = VaryHeader::merge($psr17->createResponse(200), ['  ']);
        self::assertSame('', $varyEmpty->getHeaderLine('Vary'));

        // Negative maxAge throws InvalidArgumentException
        try {
            new ApiResponder($psr17, $psr17, new ProblemDetailsResponder($psr17, $psr17), publicCacheMaxAge: -1);
            self::fail('Expected InvalidArgumentException for negative constructor max-age.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('-1', $e->getMessage());
        }

        try {
            $responder->cacheableJsonApi($doc, $anonReq, 200, [], publicMaxAge: -5);
            self::fail('Expected InvalidArgumentException for negative per-call max-age.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('-5', $e->getMessage());
        }
    }

    public function testWrappedStorageAndHydrationErrorsReturnRedacted500AndEmptyJsonArrayRejected(): void
    {
        $psr17 = new Psr17Factory();
        $prodResponder = new ApiResponder(
            $psr17,
            $psr17,
            new ProblemDetailsResponder($psr17, $psr17, debug: false),
        );
        $debugResponder = new ApiResponder(
            $psr17,
            $psr17,
            new ProblemDetailsResponder($psr17, $psr17, debug: true),
        );
        $request = $psr17->createServerRequest('POST', '/api/v1/content/node/article');

        $internalErrors = [
            'wrapped entity DB error' => new EntityException(
                'SQLSTATE[HY000]: General error: database is locked (already exists)',
                0,
                new RuntimeException('DB lock'),
            ),
            'wrapped config storage error' => new ConfigException(
                'Disk write error at /var/lib/phrame/config',
                0,
                new RuntimeException('ENOSPC'),
            ),
            'file config storage I/O error' => new ConfigException(
                'Failed to read configuration file "/var/lib/phrame/config/site.settings.json".',
            ),
            'hydration contract mismatch' => new RuntimeException('Serialized entity "fields" must be an array.'),
        ];

        foreach ($internalErrors as $label => $exception) {
            $prodRes = $prodResponder->fromThrowable($exception, $request);
            self::assertSame(500, $prodRes->getStatusCode(), $label);
            self::assertSame('application/problem+json', $prodRes->getHeaderLine('Content-Type'), $label);
            $prodJson = TestApiHarness::decodeJson($prodRes);
            self::assertSame('An internal server error occurred.', $prodJson['detail'], $label);
            self::assertArrayNotHasKey('errors', $prodJson, $label);
            self::assertArrayNotHasKey('exception', $prodJson, $label);

            $debugRes = $debugResponder->fromThrowable($exception, $request);
            self::assertSame(500, $debugRes->getStatusCode(), $label);
            $debugJson = TestApiHarness::decodeJson($debugRes);
            self::assertSame($exception->getMessage(), $debugJson['detail'], $label);
            self::assertSame($exception::class, $debugJson['exception'], $label);
        }

        // Empty JSON array [] MUST be rejected as type error (not treated as empty object {})
        try {
            $prodResponder->decodeJsonString('  []  ');
            self::fail('Expected ValidationException for JSON array [].');
        } catch (ValidationException $e) {
            self::assertSame('type', $e->errors()[0]->keyword);
        }

        // Empty JSON object {} remains valid
        self::assertSame([], $prodResponder->decodeJsonString('  {}  '));
    }
}
