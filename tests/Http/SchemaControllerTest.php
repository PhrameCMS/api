<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PHPUnit\Framework\TestCase;

final class SchemaControllerTest extends TestCase
{
    public function testSchemaIntrospectionAndErrorResponses(): void
    {
        $harness = new TestApiHarness();

        $systemActor = new class implements ActorInterface {
            public function id(): string
            {
                return 'system_seed';
            }

            public function type(): ActorType
            {
                return ActorType::Agent;
            }

            public function scopes(): array
            {
                return ['*'];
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

        $ctx = new ExecutionContext($systemActor, 'seed-schema');
        $harness->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], $ctx));
        $harness->operationBus->execute(new OperationRequest('bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article'], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], $ctx));

        $schemaReaderToken = $harness->issueToken('schema_reader', ['schema.read']);
        $noSchemaToken = $harness->issueToken('no_schema', ['config.read']);

        // 1. Unauthorized actor -> 403 Problem Details
        $forbidden = $harness->request('GET', '/api/v1/schema', $noSchemaToken);
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertSame('application/problem+json', $forbidden->getHeaderLine('Content-Type'));

        // 2. GET /api/v1/schema -> 200 with all schemas
        $allRes = $harness->request('GET', '/api/v1/schema', $schemaReaderToken);
        self::assertSame(200, $allRes->getStatusCode());
        self::assertSame('application/vnd.api+json', $allRes->getHeaderLine('Content-Type'));
        $allJson = TestApiHarness::decodeJson($allRes);
        $allItems = TestApiHarness::arr($allJson['data']);
        $firstItem = TestApiHarness::arr($allItems[0]);
        $firstAttrs = TestApiHarness::arr($firstItem['attributes']);
        $firstSchema = TestApiHarness::arr($firstAttrs['schema']);
        $allMeta = TestApiHarness::arr($allJson['meta']);
        self::assertCount(1, $allItems);
        self::assertSame('entity-schema', $firstItem['type']);
        self::assertSame('node.article', $firstItem['id']);
        self::assertArrayHasKey('title', TestApiHarness::arr($firstSchema['properties']));
        self::assertArrayHasKey('node', TestApiHarness::arr($allMeta['schemas']));

        // 3. GET /api/v1/schema/entities/{entity_type} -> 200
        $byTypeRes = $harness->request('GET', '/api/v1/schema/entities/node', $schemaReaderToken);
        self::assertSame(200, $byTypeRes->getStatusCode());
        self::assertCount(1, TestApiHarness::arr(TestApiHarness::decodeJson($byTypeRes)['data']));

        // 4. GET /api/v1/schema/entities/{entity_type}/{bundle} -> 200
        $bundleRes = $harness->request('GET', '/api/v1/schema/entities/node/article', $schemaReaderToken);
        self::assertSame(200, $bundleRes->getStatusCode());
        $bundleData = TestApiHarness::arr(TestApiHarness::decodeJson($bundleRes)['data']);
        $bundleAttrs = TestApiHarness::arr($bundleData['attributes']);
        $bundleSchema = TestApiHarness::arr($bundleAttrs['schema']);
        self::assertSame('entity-schema', $bundleData['type']);
        self::assertSame('node.article', $bundleData['id']);
        self::assertSame(['title'], $bundleSchema['required']);

        // 5. Missing entity_type or bundle -> 404 Problem Details
        $missingType = $harness->request('GET', '/api/v1/schema/entities/unknown_type', $schemaReaderToken);
        self::assertSame(404, $missingType->getStatusCode());

        $missingBundle = $harness->request('GET', '/api/v1/schema/entities/node/unknown_bundle', $schemaReaderToken);
        self::assertSame(404, $missingBundle->getStatusCode());
    }
}
