<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PHPUnit\Framework\TestCase;
use stdClass;

final class SchemaControllerTest extends TestCase
{
    public function testSchemaIntrospectionAndErrorResponses(): void
    {
        $harness = new TestApiHarness();

        $ctx = new ExecutionContext(TestApiHarness::systemActor(), 'seed-schema');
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
        self::assertSame('node', $articleAttrs['entity_type']);
        self::assertSame('article', $articleAttrs['bundle']);
        self::assertArrayNotHasKey('entityType', $articleAttrs);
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
        self::assertSame('profile', $bundleAttrs['entity_type']);
        self::assertSame('person', $bundleAttrs['bundle']);
        self::assertArrayNotHasKey('entityType', $bundleAttrs);
        self::assertSame(['first_name', 'last_name'], $bundleSchema['required']);
        self::assertSame('{first_name} {last_name}', $bundleSchema['x-phrame-label-template']);

        // 5. Missing entity_type or bundle -> 404 Problem Details
        $missingType = $harness->request('GET', '/api/v1/schema/entities/unknown_type', $schemaReaderToken);
        self::assertSame(404, $missingType->getStatusCode());

        $missingBundle = $harness->request('GET', '/api/v1/schema/entities/node/unknown_bundle', $schemaReaderToken);
        self::assertSame(404, $missingBundle->getStatusCode());
    }

    public function testEmptySchemaRegistryZeroBundleTypeAndZeroFieldBundleSerializeEmptyJsonObjects(): void
    {
        $harness = new TestApiHarness();
        $schemaReaderToken = $harness->issueToken('schema_reader', ['schema.read']);
        $ctx = new ExecutionContext(TestApiHarness::systemActor(), 'seed-empty-schema');

        // 1. Empty registry -> meta.schemas serializes as JSON object `{}` (not `[]`)
        $emptyRegistryRes = $harness->request('GET', '/api/v1/schema', $schemaReaderToken);
        self::assertSame(200, $emptyRegistryRes->getStatusCode());
        $emptyRegistryRaw = (string) $emptyRegistryRes->getBody();
        self::assertStringContainsString('"schemas":{}', $emptyRegistryRaw);
        $emptyRegistryObj = json_decode($emptyRegistryRaw, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $emptyRegistryObj);
        self::assertSame([], $emptyRegistryObj->data ?? null);
        $emptyMeta = $emptyRegistryObj->meta ?? null;
        self::assertInstanceOf(stdClass::class, $emptyMeta);
        self::assertInstanceOf(stdClass::class, $emptyMeta->schemas ?? null);
        self::assertSame([], get_object_vars($emptyMeta->schemas));

        // 2. Entity type with zero bundles + entity type with zero-field bundle
        $harness->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'empty_type', 'label' => 'Empty Type'], $ctx));
        $harness->operationBus->execute(new OperationRequest('entity_type.create', ['id' => 'node', 'label' => 'Node'], $ctx));
        $harness->operationBus->execute(new OperationRequest('bundle.create', [
            'entity_type' => 'node',
            'id' => 'blank',
            'label' => 'Blank',
        ], $ctx));

        // GET /api/v1/schema -> node.blank.properties is `{}`
        $indexRes = $harness->request('GET', '/api/v1/schema', $schemaReaderToken);
        self::assertSame(200, $indexRes->getStatusCode());
        $indexRaw = (string) $indexRes->getBody();
        self::assertStringContainsString('"properties":{}', $indexRaw);
        $indexObj = json_decode($indexRaw, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $indexObj);
        $indexData = $indexObj->data ?? null;
        self::assertIsArray($indexData);
        self::assertCount(1, $indexData);
        self::assertInstanceOf(stdClass::class, $indexData[0]);
        $indexItemAttrs = $indexData[0]->attributes ?? null;
        self::assertInstanceOf(stdClass::class, $indexItemAttrs);
        $indexItemSchema = $indexItemAttrs->schema ?? null;
        self::assertInstanceOf(stdClass::class, $indexItemSchema);
        self::assertInstanceOf(stdClass::class, $indexItemSchema->properties ?? null);
        self::assertSame([], get_object_vars($indexItemSchema->properties));

        $indexMeta = $indexObj->meta ?? null;
        self::assertInstanceOf(stdClass::class, $indexMeta);
        $indexMetaSchemas = $indexMeta->schemas ?? null;
        self::assertInstanceOf(stdClass::class, $indexMetaSchemas);
        $indexNodeMap = $indexMetaSchemas->node ?? null;
        self::assertInstanceOf(stdClass::class, $indexNodeMap);
        $indexBlankSchema = $indexNodeMap->blank ?? null;
        self::assertInstanceOf(stdClass::class, $indexBlankSchema);
        self::assertInstanceOf(stdClass::class, $indexBlankSchema->properties ?? null);
        self::assertSame([], get_object_vars($indexBlankSchema->properties));

        // GET /api/v1/schema/entities/empty_type -> meta.schemas.empty_type is `{}`
        $emptyTypeRes = $harness->request('GET', '/api/v1/schema/entities/empty_type', $schemaReaderToken);
        self::assertSame(200, $emptyTypeRes->getStatusCode());
        $emptyTypeRaw = (string) $emptyTypeRes->getBody();
        self::assertStringContainsString('"empty_type":{}', $emptyTypeRaw);
        $emptyTypeObj = json_decode($emptyTypeRaw, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $emptyTypeObj);
        $emptyTypeMeta = $emptyTypeObj->meta ?? null;
        self::assertInstanceOf(stdClass::class, $emptyTypeMeta);
        $emptyTypeSchemas = $emptyTypeMeta->schemas ?? null;
        self::assertInstanceOf(stdClass::class, $emptyTypeSchemas);
        self::assertInstanceOf(stdClass::class, $emptyTypeSchemas->empty_type ?? null);
        self::assertSame([], get_object_vars($emptyTypeSchemas->empty_type));

        // GET /api/v1/schema/entities/node/blank -> data.attributes.schema.properties is `{}`
        $showRes = $harness->request('GET', '/api/v1/schema/entities/node/blank', $schemaReaderToken);
        self::assertSame(200, $showRes->getStatusCode());
        $showRaw = (string) $showRes->getBody();
        self::assertStringContainsString('"properties":{}', $showRaw);
        $showObj = json_decode($showRaw, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $showObj);
        $showData = $showObj->data ?? null;
        self::assertInstanceOf(stdClass::class, $showData);
        $showAttrs = $showData->attributes ?? null;
        self::assertInstanceOf(stdClass::class, $showAttrs);
        $showSchema = $showAttrs->schema ?? null;
        self::assertInstanceOf(stdClass::class, $showSchema);
        self::assertInstanceOf(stdClass::class, $showSchema->properties ?? null);
        self::assertSame([], get_object_vars($showSchema->properties));
    }
}
