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
        $harness->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'node',
            'id' => 'article',
            'label' => 'Article',
            'label_template' => '{title}',
        ], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string'], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true], $ctx));

        $harness->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'profile', 'label' => 'Profile'], $ctx));
        $harness->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'profile',
            'id' => 'person',
            'label' => 'Person',
            'label_template' => '{first_name} {last_name}',
        ], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'profile', 'name' => 'first_name', 'type' => 'string'], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_storage.create', ['entity_type' => 'profile', 'name' => 'last_name', 'type' => 'string'], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'profile', 'bundle' => 'person', 'field_name' => 'first_name', 'label' => 'First Name', 'required' => true], $ctx));
        $harness->operationBus->execute(new OperationRequest('field_instance.attach', ['entity_type' => 'profile', 'bundle' => 'person', 'field_name' => 'last_name', 'label' => 'Last Name', 'required' => true], $ctx));

        $schemaReaderToken = $harness->issueToken('schema_reader', ['schema.read']);
        $noSchemaToken = $harness->issueToken('no_schema', ['config.read']);

        // 1. Unauthorized actor -> 403 Problem Details
        $forbidden = $harness->request('GET', '/api/v1/schema', $noSchemaToken);
        self::assertSame(403, $forbidden->getStatusCode());
        self::assertSame('application/problem+json', $forbidden->getHeaderLine('Content-Type'));

        // 2. GET /api/v1/schema -> 200 with all schemas including x-phrame-label-template
        $allRes = $harness->request('GET', '/api/v1/schema', $schemaReaderToken);
        self::assertSame(200, $allRes->getStatusCode());
        self::assertSame('application/vnd.api+json', $allRes->getHeaderLine('Content-Type'));
        $allJson = TestApiHarness::decodeJson($allRes);
        $allItems = TestApiHarness::arr($allJson['data']);
        $allMeta = TestApiHarness::arr($allJson['meta']);
        $allMetaSchemas = TestApiHarness::arr($allMeta['schemas']);
        self::assertCount(2, $allItems);
        self::assertArrayHasKey('node', $allMetaSchemas);
        self::assertArrayHasKey('profile', $allMetaSchemas);
        self::assertSame(
            '{title}',
            TestApiHarness::arr(TestApiHarness::arr($allMetaSchemas['node'])['article'])['x-phrame-label-template'],
        );
        self::assertSame(
            '{first_name} {last_name}',
            TestApiHarness::arr(TestApiHarness::arr($allMetaSchemas['profile'])['person'])['x-phrame-label-template'],
        );

        // 3. GET /api/v1/schema/entities/{entity_type} -> 200
        $byTypeRes = $harness->request('GET', '/api/v1/schema/entities/node', $schemaReaderToken);
        self::assertSame(200, $byTypeRes->getStatusCode());
        $byTypeItems = TestApiHarness::arr(TestApiHarness::decodeJson($byTypeRes)['data']);
        self::assertCount(1, $byTypeItems);
        $articleItem = TestApiHarness::arr($byTypeItems[0]);
        $articleAttrs = TestApiHarness::arr($articleItem['attributes']);
        $articleSchema = TestApiHarness::arr($articleAttrs['schema']);
        self::assertSame('entity-schema', $articleItem['type']);
        self::assertSame('node.article', $articleItem['id']);
        self::assertArrayHasKey('title', TestApiHarness::arr($articleSchema['properties']));
        self::assertSame('{title}', $articleSchema['x-phrame-label-template']);

        // 4. GET /api/v1/schema/entities/{entity_type}/{bundle} -> 200
        $bundleRes = $harness->request('GET', '/api/v1/schema/entities/profile/person', $schemaReaderToken);
        self::assertSame(200, $bundleRes->getStatusCode());
        $bundleData = TestApiHarness::arr(TestApiHarness::decodeJson($bundleRes)['data']);
        $bundleAttrs = TestApiHarness::arr($bundleData['attributes']);
        $bundleSchema = TestApiHarness::arr($bundleAttrs['schema']);
        self::assertSame('entity-schema', $bundleData['type']);
        self::assertSame('profile.person', $bundleData['id']);
        self::assertSame(['first_name', 'last_name'], $bundleSchema['required']);
        self::assertSame('{first_name} {last_name}', $bundleSchema['x-phrame-label-template']);

        // 5. Missing entity_type or bundle -> 404 Problem Details
        $missingType = $harness->request('GET', '/api/v1/schema/entities/unknown_type', $schemaReaderToken);
        self::assertSame(404, $missingType->getStatusCode());

        $missingBundle = $harness->request('GET', '/api/v1/schema/entities/node/unknown_bundle', $schemaReaderToken);
        self::assertSame(404, $missingBundle->getStatusCode());
    }
}
