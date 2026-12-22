<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use DateTimeImmutable;
use InvalidArgumentException;
use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Http\ContentController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Http\Support\IncludeResolver;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Api\Serializer\ResourceSerializer;
use PhrameCms\Core\Audit\NullAuditLogger;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\OperationInterface;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationMetadata;
use PhrameCms\Core\Operation\OperationRegistry;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Operation\OperationResult;
use PhrameCms\Core\Schema\JsonSchemaValidator;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Core\Security\AllowAllPolicyEnforcer;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Workflow\WorkflowState;
use PhrameCms\Routing\Http\ProblemType;
use PhrameCms\Routing\HttpKernel;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class ContentControllerTest extends TestCase
{
    public function testContentCrudRevisionsTransitionsDryRunIdempotencyAndQuerying(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);

        $adminToken = $harness->issueToken('content_admin', ['*']);
        $editorToken = $harness->issueToken('article_editor', [
            'entity.node.article.read',
            'entity.node.article.create',
            'entity.node.article.update',
            'entity.node.article.delete',
            'entity.node.article.publish',
        ]);

        // 1. Missing bearer token -> 401 RFC 9457 Problem Details
        $unauth = $harness->request('GET', '/api/v1/content/node/article');
        self::assertSame(401, $unauth->getStatusCode());
        self::assertSame('application/problem+json', $unauth->getHeaderLine('Content-Type'));
        self::assertSame('Bearer', $unauth->getHeaderLine('WWW-Authenticate'));

        // 2. Dry-run POST create -> 200 diff preview with zero DB mutations
        $dryCreate = $harness->request(
            'POST',
            '/api/v1/content/node/article?dry_run=true',
            $editorToken,
            [
                'data' => [
                    'type' => 'node--article',
                    'id' => 'art_dry',
                    'attributes' => [
                        'title' => 'Dry Run Post',
                        'slug' => 'dry-run-post',
                    ],
                ],
                'meta' => ['log_message' => 'Previewing'],
            ],
            ['X-Correlation-Id' => 'corr-dry-create'],
        );
        self::assertSame(200, $dryCreate->getStatusCode());
        self::assertSame('application/vnd.api+json', $dryCreate->getHeaderLine('Content-Type'));
        self::assertSame('corr-dry-create', $dryCreate->getHeaderLine('X-Correlation-Id'));
        $dryJson = TestApiHarness::decodeJson($dryCreate);
        $dryData = TestApiHarness::arr($dryJson['data']);
        $dryMeta = TestApiHarness::arr($dryJson['meta']);
        $dryDiff = TestApiHarness::arr($dryMeta['diff']);
        $dryAfter = TestApiHarness::arr($dryDiff['after']);
        $dryAfterFields = TestApiHarness::arr($dryAfter['fields']);
        self::assertSame('art_dry', $dryData['id']);
        self::assertTrue($dryMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryMeta);
        self::assertNull($dryDiff['before']);
        self::assertSame('Dry Run Post', $dryAfterFields['title']);

        // Confirm dry-run did not persist anything
        $listEmpty = $harness->request('GET', '/api/v1/content/node/article', $editorToken);
        self::assertSame(200, $listEmpty->getStatusCode());
        self::assertSame([], TestApiHarness::decodeJson($listEmpty)['data']);

        // 3. Live POST create with Idempotency-Key -> 201 + Location; replay returns same entity
        $createPayload = [
            'data' => [
                'type' => 'node--article',
                'attributes' => [
                    'title' => 'First Article',
                    'slug' => 'first-article',
                ],
            ],
            'meta' => ['log_message' => 'Initial create'],
        ];

        $createRes = $harness->request(
            'POST',
            '/api/v1/content/node/article',
            $editorToken,
            $createPayload,
            [
                'Idempotency-Key' => 'idem-create-1',
                'X-Correlation-Id' => 'corr-create-1',
            ],
        );
        self::assertSame(201, $createRes->getStatusCode());
        self::assertSame('application/vnd.api+json', $createRes->getHeaderLine('Content-Type'));
        self::assertSame('corr-create-1', $createRes->getHeaderLine('X-Correlation-Id'));
        $createdJson = TestApiHarness::decodeJson($createRes);
        $createdData = TestApiHarness::arr($createdJson['data']);
        $createdAttrs = TestApiHarness::arr($createdData['attributes']);
        $createdMeta = TestApiHarness::arr($createdJson['meta']);
        $articleId = TestApiHarness::str($createdData['id']);
        self::assertSame(
            '/api/v1/content/node/article/' . $articleId,
            $createRes->getHeaderLine('Location'),
        );
        self::assertSame('First Article', $createdAttrs['title']);
        self::assertSame('draft', $createdAttrs['state']);
        self::assertFalse($createdMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $createdMeta);

        // Verify correlationId landed in AuditRecord
        $audits = $harness->auditRepository->recent(limit: 10, operation: 'entity.create');
        self::assertNotEmpty($audits);
        self::assertSame('corr-create-1', $audits[0]->correlationId);

        // Replay with identical Idempotency-Key does not create a duplicate row
        $replayRes = $harness->request(
            'POST',
            '/api/v1/content/node/article',
            $editorToken,
            $createPayload,
            ['Idempotency-Key' => 'idem-create-1'],
        );
        self::assertSame(201, $replayRes->getStatusCode());
        $replayData = TestApiHarness::arr(TestApiHarness::decodeJson($replayRes)['data']);
        self::assertSame($articleId, $replayData['id']);

        $afterReplayList = TestApiHarness::decodeJson(
            $harness->request('GET', '/api/v1/content/node/article', $editorToken),
        );
        self::assertSame(1, TestApiHarness::arr($afterReplayList['meta'])['total']);

        // 4. GET single & wrong entity_type/bundle URL returns 404
        $getRes = $harness->request('GET', '/api/v1/content/node/article/' . $articleId, $editorToken);
        self::assertSame(200, $getRes->getStatusCode());
        $getAttrs = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($getRes)['data'])['attributes']);
        self::assertSame('First Article', $getAttrs['title']);

        $wrongBundleGet = $harness->request('GET', '/api/v1/content/node/page/' . $articleId, $adminToken);
        self::assertSame(404, $wrongBundleGet->getStatusCode());
        self::assertSame('application/problem+json', $wrongBundleGet->getHeaderLine('Content-Type'));

        // 5. Dry-run PATCH & live PATCH
        $dryPatch = $harness->request(
            'PATCH',
            '/api/v1/content/node/article/' . $articleId . '?dry_run=true',
            $editorToken,
            [
                'data' => [
                    'type' => 'node--article',
                    'id' => $articleId,
                    'attributes' => ['title' => 'Should Not Save'],
                ],
            ],
        );
        self::assertSame(200, $dryPatch->getStatusCode());
        $dryPatchJson = TestApiHarness::decodeJson($dryPatch);
        $dryPatchMeta = TestApiHarness::arr($dryPatchJson['meta']);
        self::assertTrue($dryPatchMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryPatchMeta);
        self::assertSame(
            'Should Not Save',
            TestApiHarness::arr(TestApiHarness::arr($dryPatchJson['data'])['attributes'])['title'],
        );

        // Verify unchanged
        $stillFirst = TestApiHarness::decodeJson(
            $harness->request('GET', '/api/v1/content/node/article/' . $articleId, $editorToken),
        );
        self::assertSame(
            'First Article',
            TestApiHarness::arr(TestApiHarness::arr($stillFirst['data'])['attributes'])['title'],
        );

        // Live PATCH
        $livePatch = $harness->request(
            'PATCH',
            '/api/v1/content/node/article/' . $articleId,
            $editorToken,
            [
                'fields' => ['title' => 'Updated Article'],
                'log_message' => 'Edited title',
            ],
        );
        self::assertSame(200, $livePatch->getStatusCode());
        $livePatchJson = TestApiHarness::decodeJson($livePatch);
        $livePatchMeta = TestApiHarness::arr($livePatchJson['meta']);
        self::assertFalse($livePatchMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $livePatchMeta);
        self::assertSame(
            'Updated Article',
            TestApiHarness::arr(TestApiHarness::arr($livePatchJson['data'])['attributes'])['title'],
        );

        // 6. Dry-run transition & live transition (draft -> published; then invalid archived -> published)
        $dryTransition = $harness->request(
            'POST',
            '/api/v1/content/node/article/' . $articleId . '/transitions?dry_run=true',
            $editorToken,
            ['data' => ['attributes' => ['state' => 'published', 'log_message' => 'Dry publish']]],
        );
        self::assertSame(200, $dryTransition->getStatusCode());
        $dryTransitionJson = TestApiHarness::decodeJson($dryTransition);
        $dryTransitionMeta = TestApiHarness::arr($dryTransitionJson['meta']);
        self::assertTrue($dryTransitionMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryTransitionMeta);
        self::assertSame(
            'published',
            TestApiHarness::arr(TestApiHarness::arr($dryTransitionJson['data'])['attributes'])['state'],
        );

        // Still draft in storage
        $currentState = TestApiHarness::arr(
            TestApiHarness::arr(
                TestApiHarness::decodeJson($harness->request('GET', '/api/v1/content/node/article/' . $articleId, $editorToken))['data'],
            )['attributes'],
        )['state'];
        self::assertSame('draft', $currentState);

        // Live transition to published, then archived, then invalid archived -> published (422)
        $publishRes = $harness->request(
            'POST',
            '/api/v1/content/node/article/' . $articleId . '/transitions',
            $editorToken,
            ['state' => 'published', 'log_message' => 'Publish live'],
        );
        self::assertSame(200, $publishRes->getStatusCode());
        self::assertSame(
            'published',
            TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($publishRes)['data'])['attributes'])['state'],
        );

        $archiveRes = $harness->request(
            'POST',
            '/api/v1/content/node/article/' . $articleId . '/transitions',
            $editorToken,
            ['state' => 'archived'],
        );
        self::assertSame(200, $archiveRes->getStatusCode());

        $invalidTransition = $harness->request(
            'POST',
            '/api/v1/content/node/article/' . $articleId . '/transitions',
            $editorToken,
            ['state' => 'published'],
        );
        self::assertSame(422, $invalidTransition->getStatusCode());
        self::assertSame('application/problem+json', $invalidTransition->getHeaderLine('Content-Type'));

        // 7. Revisions newest-first (4 revisions: create, patch, publish, archive)
        $revRes = $harness->request('GET', '/api/v1/content/node/article/' . $articleId . '/revisions', $editorToken);
        self::assertSame(200, $revRes->getStatusCode());
        $revJson = TestApiHarness::decodeJson($revRes);
        $revData = TestApiHarness::arr($revJson['data']);
        $revMeta = TestApiHarness::arr($revJson['meta']);
        self::assertSame($articleId, $revMeta['entity_id']);
        self::assertArrayNotHasKey('entityId', $revMeta);
        self::assertSame(4, $revMeta['count']);
        $latestRev = TestApiHarness::arr($revData[0]);
        $latestRevAttrs = TestApiHarness::arr($latestRev['attributes']);
        self::assertSame('entity-revision', $latestRev['type']);
        self::assertIsString($latestRev['id']);
        self::assertNotSame('', $latestRev['id']);
        self::assertArrayNotHasKey('revision_id', $latestRevAttrs);
        self::assertArrayNotHasKey('revisionId', $latestRevAttrs);
        self::assertSame($articleId, $latestRevAttrs['entity_id']);
        self::assertSame('node', $latestRevAttrs['entity_type']);
        self::assertSame('article', $latestRevAttrs['bundle']);
        self::assertArrayHasKey('log_message', $latestRevAttrs);
        self::assertArrayHasKey('actor_id', $latestRevAttrs);
        self::assertArrayHasKey('actor_type', $latestRevAttrs);
        self::assertArrayHasKey('created_at', $latestRevAttrs);
        self::assertSame('archived', $latestRevAttrs['state']);
        self::assertSame('draft', TestApiHarness::arr(TestApiHarness::arr($revData[3])['attributes'])['state']);

        // Wrong bundle on revisions -> 404
        $wrongBundleRev = $harness->request('GET', '/api/v1/content/node/page/' . $articleId . '/revisions', $adminToken);
        self::assertSame(404, $wrongBundleRev->getStatusCode());

        // 8. Filtering, sorting, pagination & sparse fieldsets
        foreach ([
            ['id' => 'art_b', 'title' => 'Beta Guide', 'slug' => 'beta', 'state' => 'published'],
            ['id' => 'art_a', 'title' => 'Alpha Guide', 'slug' => 'alpha', 'state' => 'published'],
            ['id' => 'art_c', 'title' => 'Gamma Draft', 'slug' => 'gamma', 'state' => 'draft'],
        ] as $seed) {
            $res = $harness->request('POST', '/api/v1/content/node/article', $editorToken, [
                'data' => [
                    'type' => 'node--article',
                    'id' => $seed['id'],
                    'attributes' => [
                        'title' => $seed['title'],
                        'slug' => $seed['slug'],
                        'state' => $seed['state'],
                    ],
                ],
            ]);
            self::assertSame(201, $res->getStatusCode());
        }

        $queryRes = $harness->request(
            'GET',
            '/api/v1/content/node/article?filter[state]=published&filter[title][contains]=Guide&sort=-title&page[limit]=1&page[offset]=1&fields[article]=title',
            $editorToken,
        );
        self::assertSame(200, $queryRes->getStatusCode());
        $queryJson = TestApiHarness::decodeJson($queryRes);
        $queryItems = TestApiHarness::arr($queryJson['data']);
        $queryLinks = TestApiHarness::arr($queryJson['links']);
        self::assertSame(2, TestApiHarness::arr($queryJson['meta'])['total']);
        self::assertCount(1, $queryItems);
        self::assertSame('art_a', TestApiHarness::arr($queryItems[0])['id']);
        self::assertSame(['title' => 'Alpha Guide'], TestApiHarness::arr($queryItems[0])['attributes']);
        self::assertArrayHasKey('prev', $queryLinks);
        self::assertArrayNotHasKey('next', $queryLinks);

        // 9. Dry-run DELETE & live DELETE
        $dryDelete = $harness->request(
            'DELETE',
            '/api/v1/content/node/article/' . $articleId . '?dry_run=true',
            $editorToken,
        );
        self::assertSame(200, $dryDelete->getStatusCode());
        $dryDeleteMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryDelete)['meta']);
        self::assertTrue($dryDeleteMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryDeleteMeta);
        self::assertFalse($dryDeleteMeta['deleted']);
        self::assertSame(200, $harness->request('GET', '/api/v1/content/node/article/' . $articleId, $editorToken)->getStatusCode());

        $liveDelete = $harness->request(
            'DELETE',
            '/api/v1/content/node/article/' . $articleId,
            $editorToken,
        );
        self::assertSame(200, $liveDelete->getStatusCode());
        self::assertTrue(TestApiHarness::arr(TestApiHarness::decodeJson($liveDelete)['meta'])['deleted']);
        self::assertSame(404, $harness->request('GET', '/api/v1/content/node/article/' . $articleId, $editorToken)->getStatusCode());
    }

    public function testIncludeRelationshipsAndRbacEnforcementOnIncludedResources(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);

        $adminToken = $harness->issueToken('admin', ['*']);
        $articleOnlyReader = $harness->issueToken('article_reader', [
            'entity.node.article.read',
        ]);
        $articleAndAuthorReader = $harness->issueToken('article_author_reader', [
            'entity.node.article.read',
            'entity.profile.author.read',
            'entity.taxonomy.tag.read',
        ]);

        // Seed referenced author & tags
        self::assertSame(201, $harness->request('POST', '/api/v1/content/profile/author', $adminToken, [
            'data' => [
                'type' => 'profile--author',
                'id' => 'auth_alice',
                'attributes' => ['display_name' => 'Alice Writer'],
            ],
        ])->getStatusCode());

        self::assertSame(201, $harness->request('POST', '/api/v1/content/taxonomy/tag', $adminToken, [
            'data' => [
                'type' => 'taxonomy--tag',
                'id' => 'tag_php',
                'attributes' => ['label' => 'PHP'],
            ],
        ])->getStatusCode());

        self::assertSame(201, $harness->request('POST', '/api/v1/content/taxonomy/tag', $adminToken, [
            'data' => [
                'type' => 'taxonomy--tag',
                'id' => 'tag_cms',
                'attributes' => ['label' => 'CMS'],
            ],
        ])->getStatusCode());

        self::assertSame(201, $harness->request('POST', '/api/v1/content/taxonomy/tag', $adminToken, [
            'data' => [
                'type' => 'taxonomy--tag',
                'id' => 'tag_temp',
                'attributes' => ['label' => 'Temp'],
            ],
        ])->getStatusCode());

        // Create two articles referencing the same author + tags
        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_inc_1',
                'attributes' => ['title' => 'With Refs 1', 'slug' => 'with-refs-1'],
                'relationships' => [
                    'author' => ['data' => ['type' => 'profile--author', 'id' => 'auth_alice']],
                    'tags' => ['data' => [
                        ['type' => 'taxonomy--tag', 'id' => 'tag_php'],
                        ['type' => 'taxonomy--tag', 'id' => 'tag_cms'],
                    ]],
                ],
            ],
        ])->getStatusCode());

        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_inc_2',
                'attributes' => ['title' => 'With Refs 2', 'slug' => 'with-refs-2'],
                'relationships' => [
                    'author' => ['data' => ['type' => 'profile--author', 'id' => 'auth_alice']],
                    'tags' => ['data' => [['type' => 'taxonomy--tag', 'id' => 'tag_temp']]],
                ],
            ],
        ])->getStatusCode());

        // Unforced HTTP DELETE on referenced tag_temp is blocked by referential integrity (409 Conflict)
        $blockedTagDelete = $harness->request('DELETE', '/api/v1/content/taxonomy/tag/tag_temp', $adminToken);
        self::assertSame(409, $blockedTagDelete->getStatusCode());
        self::assertSame('application/problem+json', $blockedTagDelete->getHeaderLine('Content-Type'));
        $blockedTagJson = TestApiHarness::decodeJson($blockedTagDelete);
        self::assertSame('about:blank', $blockedTagJson['type']);
        self::assertSame('Conflict', $blockedTagJson['title']);
        self::assertSame(409, $blockedTagJson['status']);
        self::assertSame('/api/v1/content/taxonomy/tag/tag_temp', $blockedTagJson['instance']);
        self::assertStringContainsString('Cannot delete entity "tag_temp": still referenced by 1 entity(ies).', TestApiHarness::str($blockedTagJson['detail']));
        self::assertArrayNotHasKey('errors', $blockedTagJson);

        // Force-delete tag_temp via OperationBus to produce a dangling reference on art_inc_2
        $harness->operationBus->execute(new OperationRequest(
            operation: 'entity.delete',
            input: ['id' => 'tag_temp', 'force' => true],
            context: $this->adminContext('force-delete-dangling-ref'),
        ));

        // 1. Actor WITHOUT permission on profile.author MUST get 403 Problem Details (no leak!)
        $forbiddenGet = $harness->request(
            'GET',
            '/api/v1/content/node/article/art_inc_1?include=author',
            $articleOnlyReader,
        );
        self::assertSame(403, $forbiddenGet->getStatusCode());
        self::assertSame('application/problem+json', $forbiddenGet->getHeaderLine('Content-Type'));

        $forbiddenList = $harness->request(
            'GET',
            '/api/v1/content/node/article?include=author',
            $articleOnlyReader,
        );
        self::assertSame(403, $forbiddenList->getStatusCode());

        // 2. Actor WITH permission gets deduplicated included resources + relationships
        $allowedGet = $harness->request(
            'GET',
            '/api/v1/content/node/article/art_inc_1?include=author,tags&fields[profile--author]=display_name',
            $articleAndAuthorReader,
        );
        self::assertSame(200, $allowedGet->getStatusCode());
        $getJson = TestApiHarness::decodeJson($allowedGet);
        $getRelationships = TestApiHarness::arr(TestApiHarness::arr($getJson['data'])['relationships']);
        $authorRel = TestApiHarness::arr($getRelationships['author']);
        $tagsRel = TestApiHarness::arr($getRelationships['tags']);
        $included = TestApiHarness::arr($getJson['included']);

        self::assertSame(
            ['type' => 'profile--author', 'id' => 'auth_alice'],
            $authorRel['data'],
        );
        self::assertCount(2, TestApiHarness::arr($tagsRel['data']));
        self::assertCount(3, $included);
        self::assertSame(['display_name' => 'Alice Writer'], TestApiHarness::arr($included[0])['attributes']);

        // List deduplicates shared author across art_inc_1 & art_inc_2, skips dangling tag_temp, AND attaches data[*].relationships
        $allowedList = $harness->request(
            'GET',
            '/api/v1/content/node/article?include=author,tags',
            $articleAndAuthorReader,
        );
        self::assertSame(200, $allowedList->getStatusCode());
        $listJson = TestApiHarness::decodeJson($allowedList);
        self::assertCount(3, TestApiHarness::arr($listJson['included']));
        $listById = [];
        foreach (TestApiHarness::arr($listJson['data']) as $rawItem) {
            $item = TestApiHarness::arr($rawItem);
            $listById[TestApiHarness::str($item['id'])] = $item;
        }
        $art1Rels = TestApiHarness::arr($listById['art_inc_1']['relationships']);
        self::assertSame(['type' => 'profile--author', 'id' => 'auth_alice'], TestApiHarness::arr($art1Rels['author'])['data']);
        self::assertCount(2, TestApiHarness::arr(TestApiHarness::arr($art1Rels['tags'])['data']));
        $art2Rels = TestApiHarness::arr($listById['art_inc_2']['relationships']);
        self::assertSame(['type' => 'profile--author', 'id' => 'auth_alice'], TestApiHarness::arr($art2Rels['author'])['data']);
        self::assertArrayNotHasKey('tags', $art2Rels);
    }

    public function testValidationAuthorizationAndConflictErrorResponses(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);

        $readOnlyToken = $harness->issueToken('reader', ['entity.node.article.read']);
        $creatorToken = $harness->issueToken('creator', [
            'entity.node.article.read',
            'entity.node.article.create',
        ]);

        // Unauthorized create -> 403 Problem Details
        $forbiddenCreate = $harness->request('POST', '/api/v1/content/node/article', $readOnlyToken, [
            'fields' => ['title' => 'Nope', 'slug' => 'nope'],
        ]);
        self::assertSame(403, $forbiddenCreate->getStatusCode());
        self::assertSame('application/problem+json', $forbiddenCreate->getHeaderLine('Content-Type'));

        // Draft-only creator cannot create with state=published -> 403
        $forbiddenPublish = $harness->request('POST', '/api/v1/content/node/article', $creatorToken, [
            'fields' => ['title' => 'Nope', 'slug' => 'nope'],
            'state' => 'published',
        ]);
        self::assertSame(403, $forbiddenPublish->getStatusCode());

        // Malformed JSON body -> 422 Problem Details
        $invalidJson = $harness->request('POST', '/api/v1/content/node/article', $creatorToken, '{invalid-json');
        self::assertSame(422, $invalidJson->getStatusCode());
        self::assertSame('application/problem+json', $invalidJson->getHeaderLine('Content-Type'));

        // Empty body -> 422
        $emptyBody = $harness->request('POST', '/api/v1/content/node/article', $creatorToken, '');
        self::assertSame(422, $emptyBody->getStatusCode());

        // Non-object JSON array -> 422
        $listJson = $harness->request('POST', '/api/v1/content/node/article', $creatorToken, '["a","b"]');
        self::assertSame(422, $listJson->getStatusCode());

        // Type mismatch in JSON:API payload -> 422
        $wrongType = $harness->request('POST', '/api/v1/content/node/article', $creatorToken, [
            'data' => [
                'type' => 'node--page',
                'attributes' => ['title' => 'Bad Type', 'slug' => 'bad-type'],
            ],
        ]);
        self::assertSame(422, $wrongType->getStatusCode());

        // Duplicate ID -> 409 Problem Details
        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $creatorToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'dup_1',
                'attributes' => ['title' => 'First', 'slug' => 'first'],
            ],
        ])->getStatusCode());

        $duplicate = $harness->request('POST', '/api/v1/content/node/article', $creatorToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'dup_1',
                'attributes' => ['title' => 'Second', 'slug' => 'second'],
            ],
        ]);
        self::assertSame(409, $duplicate->getStatusCode());
        self::assertSame('application/problem+json', $duplicate->getHeaderLine('Content-Type'));

        // Missing entity -> 404 Problem Details
        $missing = $harness->request('GET', '/api/v1/content/node/article/does_not_exist', $readOnlyToken);
        self::assertSame(404, $missing->getStatusCode());

        // Invalid query param -> 422 Problem Details
        $badQuery = $harness->request('GET', '/api/v1/content/node/article?page[limit]=999', $readOnlyToken);
        self::assertSame(422, $badQuery->getStatusCode());

        // Unrecognized query parameters -> 422 RFC 9457 Problem Details with actionable hints
        $unknownLimit = $harness->request('GET', '/api/v1/content/node/article?limit=3', $readOnlyToken);
        self::assertSame(422, $unknownLimit->getStatusCode());
        self::assertSame('application/problem+json', $unknownLimit->getHeaderLine('Content-Type'));
        $unknownLimitJson = TestApiHarness::decodeJson($unknownLimit);
        self::assertSame(ProblemType::VALIDATION_ERROR, $unknownLimitJson['type']);
        self::assertSame('Unprocessable Content', $unknownLimitJson['title']);
        self::assertSame(422, $unknownLimitJson['status']);
        self::assertSame('/api/v1/content/node/article', $unknownLimitJson['instance']);
        $unknownLimitErrors = TestApiHarness::arr($unknownLimitJson['errors']);
        self::assertCount(1, $unknownLimitErrors);
        $firstError = TestApiHarness::arr($unknownLimitErrors[0]);
        self::assertSame('limit', $firstError['path']);
        self::assertSame('additionalProperties', $firstError['keyword']);
        self::assertStringContainsString('Use "page[limit]" instead of "limit".', TestApiHarness::str($firstError['message']));

        $unknownPageSubKey = $harness->request('GET', '/api/v1/content/node/article?page[size]=5', $readOnlyToken);
        self::assertSame(422, $unknownPageSubKey->getStatusCode());
        self::assertSame('application/problem+json', $unknownPageSubKey->getHeaderLine('Content-Type'));
        $unknownPageErrors = TestApiHarness::arr(TestApiHarness::decodeJson($unknownPageSubKey)['errors']);
        self::assertSame('page.size', TestApiHarness::arr($unknownPageErrors[0])['path']);
        self::assertStringContainsString('page[limit]', TestApiHarness::str(TestApiHarness::arr($unknownPageErrors[0])['message']));

        // Numeric query parameter key -> 422 Problem Details (not 500 TypeError)
        $numericUnknownParam = $harness->request('GET', '/api/v1/content/node/article?123=bar', $readOnlyToken);
        self::assertSame(422, $numericUnknownParam->getStatusCode());
        self::assertSame('application/problem+json', $numericUnknownParam->getHeaderLine('Content-Type'));
        $numericUnknownErrors = TestApiHarness::arr(TestApiHarness::decodeJson($numericUnknownParam)['errors']);
        self::assertSame('123', TestApiHarness::arr($numericUnknownErrors[0])['path']);
        self::assertSame('additionalProperties', TestApiHarness::arr($numericUnknownErrors[0])['keyword']);

        // Missing state in transition -> 422
        $missingState = $harness->request('POST', '/api/v1/content/node/article/dup_1/transitions', $creatorToken, [
            'data' => ['attributes' => []],
        ]);
        self::assertSame(422, $missingState->getStatusCode());

        // Mismatched ID in PATCH -> 422
        $mismatchId = $harness->request('PATCH', '/api/v1/content/node/article/dup_1', $creatorToken, [
            'data' => ['id' => 'other_id', 'attributes' => ['title' => 'X']],
        ]);
        self::assertSame(422, $mismatchId->getStatusCode());
    }

    public function testCompositeLabelTemplateDisplayLabelAcrossEndpointsSparseFieldsetsAndIncludes(): void
    {
        $harness = new TestApiHarness();

        $ctx = new ExecutionContext(TestApiHarness::systemActor(), 'seed-display-label');
        $ops = [
            ['entity_type.create', ['id' => 'profile', 'label' => 'Profile']],
            ['bundle.create', [
                'entity_type' => 'profile',
                'id' => 'person',
                'label' => 'Person',
                'default_state' => 'published',
                'label_template' => '{first_name} {last_name}',
            ]],
            ['field_storage.create', ['entity_type' => 'profile', 'name' => 'first_name', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'profile', 'name' => 'last_name', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'profile', 'bundle' => 'person', 'field_name' => 'first_name', 'label' => 'First Name', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'profile', 'bundle' => 'person', 'field_name' => 'last_name', 'label' => 'Last Name', 'required' => true]],

            ['entity_type.create', ['id' => 'node', 'label' => 'Node']],
            ['bundle.create', [
                'entity_type' => 'node',
                'id' => 'article',
                'label' => 'Article',
                'default_state' => 'draft',
                'label_template' => '{title} ({state})',
            ]],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'slug', 'type' => 'string']],
            ['field_storage.create', [
                'entity_type' => 'node',
                'name' => 'author',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'profile', 'target_bundles' => ['person']],
            ]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'slug', 'label' => 'Slug', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'author', 'label' => 'Author', 'required' => false]],
        ];

        foreach ($ops as [$op, $input]) {
            $harness->operationBus->execute(new OperationRequest($op, $input, $ctx));
        }

        $adminToken = $harness->issueToken('display_label_admin', ['*']);

        // 1. POST create person -> meta.display_label reflects composite template
        $personCreate = $harness->request('POST', '/api/v1/content/profile/person', $adminToken, [
            'data' => [
                'type' => 'profile--person',
                'id' => 'person_ada',
                'attributes' => [
                    'first_name' => 'Ada',
                    'last_name' => 'Lovelace',
                ],
            ],
        ]);
        self::assertSame(201, $personCreate->getStatusCode());
        $personData = TestApiHarness::arr(TestApiHarness::decodeJson($personCreate)['data']);
        $personMeta = TestApiHarness::arr($personData['meta']);
        self::assertSame('Ada Lovelace', $personMeta['display_label']);
        self::assertArrayHasKey('revision_id', $personMeta);
        self::assertArrayNotHasKey('displayLabel', $personMeta);
        self::assertArrayNotHasKey('revisionId', $personMeta);

        // 2. POST create article referencing person_ada -> meta.display_label resolves composite template
        $articleCreate = $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_ada',
                'attributes' => [
                    'title' => 'Analytical Engine',
                    'slug' => 'analytical-engine',
                ],
                'relationships' => [
                    'author' => ['data' => ['type' => 'profile--person', 'id' => 'person_ada']],
                ],
            ],
        ]);
        self::assertSame(201, $articleCreate->getStatusCode());
        $articleCreateData = TestApiHarness::arr(TestApiHarness::decodeJson($articleCreate)['data']);
        self::assertSame('Analytical Engine (draft)', TestApiHarness::arr($articleCreateData['meta'])['display_label']);

        // 3. GET single with ?include=author and sparse fieldsets -> both primary and included preserve meta.display_label
        $getSingle = $harness->request(
            'GET',
            '/api/v1/content/node/article/art_ada?include=author&fields[node--article]=slug&fields[profile--person]=first_name',
            $adminToken,
        );
        self::assertSame(200, $getSingle->getStatusCode());
        $getSingleJson = TestApiHarness::decodeJson($getSingle);
        $singleData = TestApiHarness::arr($getSingleJson['data']);
        $singleIncluded = TestApiHarness::arr($getSingleJson['included']);
        self::assertSame(['slug' => 'analytical-engine'], $singleData['attributes']);
        self::assertSame('Analytical Engine (draft)', TestApiHarness::arr($singleData['meta'])['display_label']);
        self::assertCount(1, $singleIncluded);
        $includedPerson = TestApiHarness::arr($singleIncluded[0]);
        self::assertSame(['first_name' => 'Ada'], $includedPerson['attributes']);
        self::assertSame('Ada Lovelace', TestApiHarness::arr($includedPerson['meta'])['display_label']);

        // 4. GET collection with ?include=author and sparse fieldsets -> both primary and included preserve meta.display_label
        $getList = $harness->request(
            'GET',
            '/api/v1/content/node/article?include=author&fields[node--article]=slug&fields[profile--person]=last_name',
            $adminToken,
        );
        self::assertSame(200, $getList->getStatusCode());
        $getListJson = TestApiHarness::decodeJson($getList);
        $listData = TestApiHarness::arr($getListJson['data']);
        $listIncluded = TestApiHarness::arr($getListJson['included']);
        self::assertCount(1, $listData);
        $listItem = TestApiHarness::arr($listData[0]);
        self::assertSame(['slug' => 'analytical-engine'], $listItem['attributes']);
        self::assertSame('Analytical Engine (draft)', TestApiHarness::arr($listItem['meta'])['display_label']);
        self::assertCount(1, $listIncluded);
        $listIncludedPerson = TestApiHarness::arr($listIncluded[0]);
        self::assertSame(['last_name' => 'Lovelace'], $listIncludedPerson['attributes']);
        self::assertSame('Ada Lovelace', TestApiHarness::arr($listIncludedPerson['meta'])['display_label']);

        // 5. PATCH updates fields -> meta.display_label reflects updated composite label
        $patchRes = $harness->request('PATCH', '/api/v1/content/node/article/art_ada', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_ada',
                'attributes' => ['title' => 'Notes on Engine'],
            ],
        ]);
        self::assertSame(200, $patchRes->getStatusCode());
        $patchData = TestApiHarness::arr(TestApiHarness::decodeJson($patchRes)['data']);
        self::assertSame('Notes on Engine (draft)', TestApiHarness::arr($patchData['meta'])['display_label']);

        // 6. POST .../transitions -> meta.display_label reflects updated workflow state
        $transitionRes = $harness->request('POST', '/api/v1/content/node/article/art_ada/transitions', $adminToken, [
            'state' => 'published',
        ]);
        self::assertSame(200, $transitionRes->getStatusCode());
        $transitionData = TestApiHarness::arr(TestApiHarness::decodeJson($transitionRes)['data']);
        self::assertSame('Notes on Engine (published)', TestApiHarness::arr($transitionData['meta'])['display_label']);
    }

    public function testMutationEndpointsReturn404WithZeroMutationOnEntityTypeOrBundleMismatch(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);
        $this->seedAlternativeScopeBundles($harness);

        $adminToken = $harness->issueToken('scope_admin', ['*']);
        $targetId = 'item_scope_1';

        $createRes = $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => $targetId,
                'attributes' => [
                    'title' => 'Scoped Original',
                    'slug' => 'scoped-original',
                ],
            ],
        ]);
        self::assertSame(201, $createRes->getStatusCode());

        $mismatchedRoutes = [
            'wrong_bundle' => [
                'base' => '/api/v1/content/node/page/' . $targetId,
                'jsonApiType' => 'node--page',
                'leakNeedle' => 'article',
            ],
            'wrong_entity_type' => [
                'base' => '/api/v1/content/media/article/' . $targetId,
                'jsonApiType' => 'media--article',
                'leakNeedle' => 'node',
            ],
        ];

        foreach ($mismatchedRoutes as $route) {
            $base = $route['base'];
            $jsonApiType = $route['jsonApiType'];
            $leakNeedle = $route['leakNeedle'];

            // PATCH live & ?dry_run=true with flat and JSON:API payloads
            foreach ([$base, $base . '?dry_run=true'] as $patchUrl) {
                $flatPatch = $harness->request('PATCH', $patchUrl, $adminToken, [
                    'fields' => ['title' => 'Hijacked Title'],
                    'log_message' => 'Should fail scope check',
                ]);
                $this->assertScopedNotFoundResponse($flatPatch, $leakNeedle);

                $jsonApiPatch = $harness->request('PATCH', $patchUrl, $adminToken, [
                    'data' => [
                        'type' => $jsonApiType,
                        'id' => $targetId,
                        'attributes' => ['title' => 'Hijacked JSON:API Title'],
                    ],
                ]);
                $this->assertScopedNotFoundResponse($jsonApiPatch, $leakNeedle);
            }

            // POST .../transitions live & ?dry_run=true with flat and JSON:API payloads
            foreach ([$base . '/transitions', $base . '/transitions?dry_run=true'] as $transitionUrl) {
                $flatTransition = $harness->request('POST', $transitionUrl, $adminToken, [
                    'state' => 'published',
                    'log_message' => 'Should fail scope check',
                ]);
                $this->assertScopedNotFoundResponse($flatTransition, $leakNeedle);

                $jsonApiTransition = $harness->request('POST', $transitionUrl, $adminToken, [
                    'data' => [
                        'type' => $jsonApiType,
                        'id' => $targetId,
                        'attributes' => ['state' => 'in_review'],
                    ],
                ]);
                $this->assertScopedNotFoundResponse($jsonApiTransition, $leakNeedle);
            }

            // DELETE live & ?dry_run=true
            foreach ([$base, $base . '?dry_run=true'] as $deleteUrl) {
                $deleteRes = $harness->request('DELETE', $deleteUrl, $adminToken);
                $this->assertScopedNotFoundResponse($deleteRes, $leakNeedle);
            }
        }

        // Verify zero state mutation and zero extra revisions on the target entity
        $getRes = $harness->request('GET', '/api/v1/content/node/article/' . $targetId, $adminToken);
        self::assertSame(200, $getRes->getStatusCode());
        $attrs = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($getRes)['data'])['attributes']);
        self::assertSame('Scoped Original', $attrs['title']);
        self::assertSame('scoped-original', $attrs['slug']);
        self::assertSame('draft', $attrs['state']);

        $revisionsRes = $harness->request('GET', '/api/v1/content/node/article/' . $targetId . '/revisions', $adminToken);
        self::assertSame(200, $revisionsRes->getStatusCode());
        $revisionsJson = TestApiHarness::decodeJson($revisionsRes);
        self::assertSame(1, TestApiHarness::arr($revisionsJson['meta'])['count']);
        self::assertCount(1, TestApiHarness::arr($revisionsJson['data']));
    }

    public function testWriteOnlyActorsWithoutReadPermissionSucceedOnMatchingMutationUrls(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);
        $this->seedAlternativeScopeBundles($harness);

        $adminToken = $harness->issueToken('scope_admin', ['*']);
        $targetId = 'item_write_only_1';

        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => $targetId,
                'attributes' => [
                    'title' => 'Write Only Initial',
                    'slug' => 'write-only-initial',
                ],
            ],
        ])->getStatusCode());

        $updateOnlyToken = $harness->issueToken('update_only', ['entity.node.article.update']);
        $publishOnlyToken = $harness->issueToken('publish_only', ['entity.node.article.publish']);
        $deleteOnlyToken = $harness->issueToken('delete_only', ['entity.node.article.delete']);

        // Confirm none of the write-only tokens hold .read permission
        foreach ([$updateOnlyToken, $publishOnlyToken, $deleteOnlyToken] as $token) {
            $deniedGet = $harness->request('GET', '/api/v1/content/node/article/' . $targetId, $token);
            self::assertSame(403, $deniedGet->getStatusCode());
            self::assertSame('application/problem+json', $deniedGet->getHeaderLine('Content-Type'));
        }

        // Mismatched URLs for a bundle the actor holds NO write permission on are denied (403) before any record
        // lookup (phramecms/entity pre-checks bundle permissions), so the response never depends on existence.
        foreach ([
            ['PATCH', '/api/v1/content/node/page/' . $targetId, $updateOnlyToken, ['fields' => ['title' => 'Should Not Update']]],
            ['PATCH', '/api/v1/content/media/article/' . $targetId . '?dry_run=true', $updateOnlyToken, ['fields' => ['title' => 'Should Not Update']]],
            ['POST', '/api/v1/content/node/page/' . $targetId . '/transitions', $publishOnlyToken, ['state' => 'published']],
            ['DELETE', '/api/v1/content/media/article/' . $targetId, $deleteOnlyToken, null],
        ] as [$method, $uri, $token, $payload]) {
            self::assertSame(403, $harness->request($method, $uri, $token, $payload)->getStatusCode(), $method . ' ' . $uri);
        }

        // When the actor DOES hold write permission on the URL's bundle but the record belongs to another bundle,
        // the response is 404 (indistinguishable from a missing record) and never leaks the real bundle.
        $pageUpdateToken = $harness->issueToken('page_update', ['entity.node.page.update']);
        $mediaUpdateToken = $harness->issueToken('media_update', ['entity.media.article.update']);
        $pagePublishToken = $harness->issueToken('page_publish', ['entity.node.page.publish']);
        $mediaDeleteToken = $harness->issueToken('media_delete', ['entity.media.article.delete']);

        $this->assertScopedNotFoundResponse(
            $harness->request('PATCH', '/api/v1/content/node/page/' . $targetId, $pageUpdateToken, [
                'fields' => ['title' => 'Should Not Update'],
            ]),
            'article',
        );
        $this->assertScopedNotFoundResponse(
            $harness->request('PATCH', '/api/v1/content/media/article/' . $targetId . '?dry_run=true', $mediaUpdateToken, [
                'fields' => ['title' => 'Should Not Update'],
            ]),
            'node',
        );
        $this->assertScopedNotFoundResponse(
            $harness->request('POST', '/api/v1/content/node/page/' . $targetId . '/transitions', $pagePublishToken, [
                'state' => 'published',
            ]),
            'article',
        );
        $this->assertScopedNotFoundResponse(
            $harness->request('DELETE', '/api/v1/content/media/article/' . $targetId, $mediaDeleteToken),
            'node',
        );

        // 1. Update-only actor: dry-run PATCH, live PATCH, dry-run transition to in_review, live transition to in_review
        $dryPatch = $harness->request('PATCH', '/api/v1/content/node/article/' . $targetId . '?dry_run=true', $updateOnlyToken, [
            'fields' => ['title' => 'Write Only Dry'],
        ]);
        self::assertSame(200, $dryPatch->getStatusCode());
        self::assertTrue(TestApiHarness::arr(TestApiHarness::decodeJson($dryPatch)['meta'])['dry_run']);

        $livePatch = $harness->request('PATCH', '/api/v1/content/node/article/' . $targetId, $updateOnlyToken, [
            'fields' => ['title' => 'Write Only Updated'],
        ]);
        self::assertSame(200, $livePatch->getStatusCode());
        $livePatchJson = TestApiHarness::decodeJson($livePatch);
        self::assertFalse(TestApiHarness::arr($livePatchJson['meta'])['dry_run']);
        self::assertSame('Write Only Updated', TestApiHarness::arr(TestApiHarness::arr($livePatchJson['data'])['attributes'])['title']);

        $dryReview = $harness->request('POST', '/api/v1/content/node/article/' . $targetId . '/transitions?dry_run=true', $updateOnlyToken, [
            'state' => 'in_review',
        ]);
        self::assertSame(200, $dryReview->getStatusCode());
        self::assertTrue(TestApiHarness::arr(TestApiHarness::decodeJson($dryReview)['meta'])['dry_run']);

        $liveReview = $harness->request('POST', '/api/v1/content/node/article/' . $targetId . '/transitions', $updateOnlyToken, [
            'state' => 'in_review',
        ]);
        self::assertSame(200, $liveReview->getStatusCode());
        self::assertSame('in_review', TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($liveReview)['data'])['attributes'])['state']);

        // 2. Publish-only actor: dry-run & live transition to published
        $dryPublish = $harness->request('POST', '/api/v1/content/node/article/' . $targetId . '/transitions?dry_run=true', $publishOnlyToken, [
            'state' => 'published',
        ]);
        self::assertSame(200, $dryPublish->getStatusCode());
        self::assertTrue(TestApiHarness::arr(TestApiHarness::decodeJson($dryPublish)['meta'])['dry_run']);

        $livePublish = $harness->request('POST', '/api/v1/content/node/article/' . $targetId . '/transitions', $publishOnlyToken, [
            'state' => 'published',
        ]);
        self::assertSame(200, $livePublish->getStatusCode());
        $livePublishJson = TestApiHarness::decodeJson($livePublish);
        self::assertFalse(TestApiHarness::arr($livePublishJson['meta'])['dry_run']);
        self::assertSame('published', TestApiHarness::arr(TestApiHarness::arr($livePublishJson['data'])['attributes'])['state']);

        // 3. Delete-only actor: dry-run & live DELETE
        $dryDelete = $harness->request('DELETE', '/api/v1/content/node/article/' . $targetId . '?dry_run=true', $deleteOnlyToken);
        self::assertSame(200, $dryDelete->getStatusCode());
        $dryDeleteMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryDelete)['meta']);
        self::assertTrue($dryDeleteMeta['dry_run']);
        self::assertFalse($dryDeleteMeta['deleted']);

        $liveDelete = $harness->request('DELETE', '/api/v1/content/node/article/' . $targetId, $deleteOnlyToken);
        self::assertSame(200, $liveDelete->getStatusCode());
        $liveDeleteMeta = TestApiHarness::arr(TestApiHarness::decodeJson($liveDelete)['meta']);
        self::assertFalse($liveDeleteMeta['dry_run']);
        self::assertTrue($liveDeleteMeta['deleted']);

        self::assertSame(404, $harness->request('GET', '/api/v1/content/node/article/' . $targetId, $adminToken)->getStatusCode());
    }

    public function testDeleteReferencedEntityReturns409ConflictProblemDetailsWithoutDeleting(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);

        $adminToken = $harness->issueToken('ref_delete_admin', ['*']);

        self::assertSame(201, $harness->request('POST', '/api/v1/content/profile/author', $adminToken, [
            'data' => [
                'type' => 'profile--author',
                'id' => 'auth_ref',
                'attributes' => ['display_name' => 'Referenced Author'],
            ],
        ])->getStatusCode());

        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_ref',
                'attributes' => ['title' => 'Referencing Article', 'slug' => 'referencing-article'],
                'relationships' => [
                    'author' => ['data' => ['type' => 'profile--author', 'id' => 'auth_ref']],
                ],
            ],
        ])->getStatusCode());

        foreach ([
            '/api/v1/content/profile/author/auth_ref',
            '/api/v1/content/profile/author/auth_ref?dry_run=true',
        ] as $deleteUri) {
            $conflict = $harness->request(
                'DELETE',
                $deleteUri,
                $adminToken,
                null,
                ['X-Correlation-Id' => 'corr-ref-conflict'],
            );
            self::assertSame(409, $conflict->getStatusCode());
            self::assertSame('application/problem+json', $conflict->getHeaderLine('Content-Type'));
            self::assertSame('corr-ref-conflict', $conflict->getHeaderLine('X-Correlation-Id'));

            $problem = TestApiHarness::decodeJson($conflict);
            self::assertSame('about:blank', $problem['type']);
            self::assertSame('Conflict', $problem['title']);
            self::assertSame(409, $problem['status']);
            self::assertSame('/api/v1/content/profile/author/auth_ref', $problem['instance']);
            self::assertArrayNotHasKey('errors', $problem);

            $detail = TestApiHarness::str($problem['detail']);
            self::assertStringContainsString('Cannot delete entity "auth_ref": still referenced by 1 entity(ies).', $detail);
            self::assertStringContainsString('art_ref', $detail);
            self::assertStringContainsString('author', $detail);
        }

        // Entity remains intact after blocked delete attempts
        $stillPresent = $harness->request('GET', '/api/v1/content/profile/author/auth_ref', $adminToken);
        self::assertSame(200, $stillPresent->getStatusCode());

        // Clearing the reference allows DELETE to succeed
        $clearRef = $harness->request('PATCH', '/api/v1/content/node/article/art_ref', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_ref',
                'relationships' => [
                    'author' => ['data' => null],
                ],
            ],
        ]);
        self::assertSame(200, $clearRef->getStatusCode());

        $deleteAfterUnlink = $harness->request('DELETE', '/api/v1/content/profile/author/auth_ref', $adminToken);
        self::assertSame(200, $deleteAfterUnlink->getStatusCode());
        self::assertTrue(TestApiHarness::arr(TestApiHarness::decodeJson($deleteAfterUnlink)['meta'])['deleted']);
        self::assertSame(404, $harness->request('GET', '/api/v1/content/profile/author/auth_ref', $adminToken)->getStatusCode());
    }

    public function testHiddenApiVisibleFieldsAreRedactedInRevisionsAndMutationDiffs(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);

        $ctx = $this->adminContext('seed-hidden-field');
        $harness->operationBus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'node', 'name' => 'secret_note', 'type' => 'string'],
            context: $ctx,
        ));
        $harness->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'secret_note',
                'label' => 'Secret Note',
                'required' => false,
                'api_visible' => false,
            ],
            context: $ctx,
        ));

        $adminToken = $harness->issueToken('admin_token', ['*']);

        // 1. Create (live + dry_run): meta.diff.after.fields must redact secret_note
        $dryCreate = $harness->request('POST', '/api/v1/content/node/article?dry_run=true', $adminToken, [
            'fields' => ['title' => 'Dry Secret', 'slug' => 'dry-secret', 'secret_note' => 'TOP-SECRET-DRY'],
        ]);
        self::assertSame(200, $dryCreate->getStatusCode());
        $dryCreateDiff = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($dryCreate)['meta'])['diff']);
        $dryCreateAfterFields = TestApiHarness::arr(TestApiHarness::arr($dryCreateDiff['after'])['fields']);
        self::assertArrayHasKey('title', $dryCreateAfterFields);
        self::assertArrayNotHasKey('secret_note', $dryCreateAfterFields);

        $liveCreate = $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'id' => 'art_hidden_1',
            'fields' => ['title' => 'Live Secret', 'slug' => 'live-secret', 'secret_note' => 'TOP-SECRET-V1'],
        ]);
        self::assertSame(201, $liveCreate->getStatusCode());
        $createDiff = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($liveCreate)['meta'])['diff']);
        $createAfterFields = TestApiHarness::arr(TestApiHarness::arr($createDiff['after'])['fields']);
        self::assertArrayNotHasKey('secret_note', $createAfterFields);

        // 2. Update (dry_run + live): meta.diff.before.fields & after.fields must redact secret_note
        $dryUpdate = $harness->request('PATCH', '/api/v1/content/node/article/art_hidden_1?dry_run=true', $adminToken, [
            'fields' => ['title' => 'Updated Dry', 'secret_note' => 'TOP-SECRET-V2-DRY'],
        ]);
        self::assertSame(200, $dryUpdate->getStatusCode());
        $dryUpdateDiff = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($dryUpdate)['meta'])['diff']);
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($dryUpdateDiff['before'])['fields']));
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($dryUpdateDiff['after'])['fields']));

        $liveUpdate = $harness->request('PATCH', '/api/v1/content/node/article/art_hidden_1', $adminToken, [
            'fields' => ['title' => 'Updated Live', 'secret_note' => 'TOP-SECRET-V2'],
        ]);
        self::assertSame(200, $liveUpdate->getStatusCode());
        $liveUpdateDiff = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($liveUpdate)['meta'])['diff']);
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($liveUpdateDiff['before'])['fields']));
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($liveUpdateDiff['after'])['fields']));

        // 3. Transition (dry_run + live): meta.diff.before.fields & after.fields must redact secret_note
        $dryTransitionRes = $harness->request('POST', '/api/v1/content/node/article/art_hidden_1/transitions?dry_run=true', $adminToken, [
            'state' => 'published',
        ]);
        self::assertSame(200, $dryTransitionRes->getStatusCode());
        $dryTransitionMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryTransitionRes)['meta']);
        self::assertTrue($dryTransitionMeta['dry_run']);
        $dryTransitionDiff = TestApiHarness::arr($dryTransitionMeta['diff']);
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($dryTransitionDiff['before'])['fields']));
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($dryTransitionDiff['after'])['fields']));

        $transitionRes = $harness->request('POST', '/api/v1/content/node/article/art_hidden_1/transitions', $adminToken, [
            'state' => 'published',
        ]);
        self::assertSame(200, $transitionRes->getStatusCode());
        $transitionDiff = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($transitionRes)['meta'])['diff']);
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($transitionDiff['before'])['fields']));
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($transitionDiff['after'])['fields']));

        // 4. GET /revisions: every historical revision must redact secret_note while preserving visible fields
        $revisionsRes = $harness->request('GET', '/api/v1/content/node/article/art_hidden_1/revisions', $adminToken);
        self::assertSame(200, $revisionsRes->getStatusCode());
        $revisionsData = TestApiHarness::arr(TestApiHarness::decodeJson($revisionsRes)['data']);
        self::assertCount(3, $revisionsData);
        foreach ($revisionsData as $rawRev) {
            $revFields = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::arr($rawRev)['attributes'])['fields']);
            self::assertArrayHasKey('title', $revFields);
            self::assertArrayNotHasKey('secret_note', $revFields);
        }

        // 5. Delete (dry_run + live): meta.diff.before.fields must redact secret_note
        $dryDelete = $harness->request('DELETE', '/api/v1/content/node/article/art_hidden_1?dry_run=true', $adminToken);
        self::assertSame(200, $dryDelete->getStatusCode());
        $dryDeleteDiff = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($dryDelete)['meta'])['diff']);
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($dryDeleteDiff['before'])['fields']));

        $liveDelete = $harness->request('DELETE', '/api/v1/content/node/article/art_hidden_1', $adminToken);
        self::assertSame(200, $liveDelete->getStatusCode());
        $liveDeleteDiff = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($liveDelete)['meta'])['diff']);
        self::assertArrayNotHasKey('secret_note', TestApiHarness::arr(TestApiHarness::arr($liveDeleteDiff['before'])['fields']));
    }

    public function testAuthenticatedGetAndRevisionsCloseCrossBundleReadOracle(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);
        $this->seedAlternativeScopeBundles($harness);

        $adminToken = $harness->issueToken('admin_token', ['*']);
        $noPermToken = $harness->issueToken('no_perm', ['config.read']);
        $articleOnlyReader = $harness->issueToken('article_reader', ['entity.node.article.read']);

        self::assertSame(201, $harness->request('POST', '/api/v1/content/media/article', $adminToken, [
            'id' => 'media_secret_1',
            'fields' => ['title' => 'Private Media Item'],
        ])->getStatusCode());

        // 1. Authenticated actor with ZERO entity permissions probing via node/article:
        //    MUST receive 403 citing ONLY node.article (never leaking media.article or whether ID exists)
        foreach ([
            '/api/v1/content/node/article/media_secret_1',
            '/api/v1/content/node/article/does_not_exist',
            '/api/v1/content/node/article/media_secret_1/revisions',
            '/api/v1/content/node/article/does_not_exist/revisions',
        ] as $probePath) {
            $res = $harness->request('GET', $probePath, $noPermToken);
            self::assertSame(403, $res->getStatusCode(), $probePath);
            $detail = TestApiHarness::str(TestApiHarness::decodeJson($res)['detail']);
            self::assertStringContainsString('entity.node.article.read', $detail, $probePath);
            self::assertStringNotContainsString('media.article', $detail, $probePath);
        }

        // 2. Authenticated actor with read access ONLY on node/article probing a media/article ID:
        //    MUST receive 404 Not Found (identical to missing ID; zero bundle-name leak)
        $crossBundleGet = $harness->request('GET', '/api/v1/content/node/article/media_secret_1', $articleOnlyReader);
        $this->assertScopedNotFoundResponse($crossBundleGet, 'media.article');

        $crossBundleRevs = $harness->request('GET', '/api/v1/content/node/article/media_secret_1/revisions', $articleOnlyReader);
        $this->assertScopedNotFoundResponse($crossBundleRevs, 'media.article');
    }

    public function testIncludesIgnoreNonReferenceFieldsAndEnforceCaps(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);

        $ctx = $this->adminContext('seed-long-body');
        $harness->operationBus->execute(new OperationRequest(
            operation: 'field_storage.create',
            input: ['entity_type' => 'node', 'name' => 'body', 'type' => 'text'],
            context: $ctx,
        ));
        $harness->operationBus->execute(new OperationRequest(
            operation: 'field_instance.attach',
            input: [
                'entity_type' => 'node',
                'bundle' => 'article',
                'field_name' => 'body',
                'label' => 'Body',
                'required' => false,
            ],
            context: $ctx,
        ));

        $adminToken = $harness->issueToken('admin_token', ['*']);

        foreach (['tag_cap_1', 'tag_cap_2', 'tag_cap_3'] as $tagId) {
            self::assertSame(201, $harness->request('POST', '/api/v1/content/taxonomy/tag', $adminToken, [
                'id' => $tagId,
                'fields' => ['label' => $tagId],
            ])->getStatusCode());
        }

        $longBody = str_repeat('Long article body text exceeding 64 characters. ', 5);
        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'id' => 'art_body_1',
            'fields' => [
                'title' => 'Long Body Article',
                'slug' => 'long-body-article',
                'body' => $longBody,
                'tags' => ['tag_cap_1', 'tag_cap_2', 'tag_cap_3'],
            ],
        ])->getStatusCode());

        // 1. ?include=body on >64-char non-reference field MUST return 200 without calling entity.get or throwing 422
        $bodyIncludeRes = $harness->request('GET', '/api/v1/content/node/article/art_body_1?include=body', $adminToken);
        self::assertSame(200, $bodyIncludeRes->getStatusCode());
        $bodyIncludeJson = TestApiHarness::decodeJson($bodyIncludeRes);
        self::assertArrayNotHasKey('included', $bodyIncludeJson);
        self::assertArrayNotHasKey('relationships', TestApiHarness::arr($bodyIncludeJson['data']));

        // 1b. Short (<= 64 char) non-reference string field whose value matches an existing entity ID MUST also be ignored by resolveIncludeableFields()
        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'id' => 'art_short_nonref',
            'fields' => [
                'title' => 'Short NonRef',
                'slug' => 'tag_cap_1',
            ],
        ])->getStatusCode());
        $shortNonRefRes = $harness->request('GET', '/api/v1/content/node/article/art_short_nonref?include=slug', $adminToken);
        self::assertSame(200, $shortNonRefRes->getStatusCode());
        $shortNonRefJson = TestApiHarness::decodeJson($shortNonRefRes);
        self::assertArrayNotHasKey('included', $shortNonRefJson);
        self::assertArrayNotHasKey('relationships', TestApiHarness::arr($shortNonRefJson['data']));

        // 2. Exceeding default QueryParser caps (>10 includes or >10 sort clauses) returns 422
        $tooManyIncludes = $harness->request(
            'GET',
            '/api/v1/content/node/article?include=a,b,c,d,e,f,g,h,i,j,k',
            $adminToken,
        );
        self::assertSame(422, $tooManyIncludes->getStatusCode());

        $tooManySorts = $harness->request(
            'GET',
            '/api/v1/content/node/article?sort=a,b,c,d,e,f,g,h,i,j,k',
            $adminToken,
        );
        self::assertSame(422, $tooManySorts->getStatusCode());

        $tooManyFilterParts = [];
        for ($i = 1; $i <= 21; $i++) {
            $tooManyFilterParts[] = sprintf('filter[f%d]=%d', $i, $i);
        }
        $tooManyFilters = $harness->request(
            'GET',
            '/api/v1/content/node/article?' . implode('&', $tooManyFilterParts),
            $adminToken,
        );
        self::assertSame(422, $tooManyFilters->getStatusCode());
        $tooManyFilterErrors = TestApiHarness::arr(TestApiHarness::decodeJson($tooManyFilters)['errors']);
        self::assertSame('filter', TestApiHarness::arr($tooManyFilterErrors[0])['path']);
        self::assertSame('maxProperties', TestApiHarness::arr($tooManyFilterErrors[0])['keyword']);

        // 3. ContentController $maxResolvedIncludes cap bounds total sideloaded entities per request
        $container = $harness->kernel->container();
        $queryParser = $container->get(QueryParserInterface::class);
        $serializer = $container->get(ResourceSerializerInterface::class);
        $responder = $container->get(ApiResponder::class);
        $schemaRegistry = $container->get(EntitySchemaRegistryInterface::class);
        $policyEnforcer = $container->get(PolicyEnforcerInterface::class);
        assert($queryParser instanceof QueryParserInterface);
        assert($serializer instanceof ResourceSerializerInterface);
        assert($responder instanceof ApiResponder);
        assert($schemaRegistry instanceof EntitySchemaRegistryInterface);
        assert($policyEnforcer instanceof PolicyEnforcerInterface);

        try {
            new ContentController(
                operationBus: $harness->operationBus,
                queryParser: $queryParser,
                serializer: $serializer,
                responder: $responder,
                schemaRegistry: $schemaRegistry,
                policyEnforcer: $policyEnforcer,
                maxResolvedIncludes: 0,
            );
            self::fail('Expected InvalidArgumentException for maxResolvedIncludes: 0.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Max resolved includes', $e->getMessage());
        }

        $cappedController = new ContentController(
            operationBus: $harness->operationBus,
            queryParser: $queryParser,
            serializer: $serializer,
            responder: $responder,
            schemaRegistry: $schemaRegistry,
            policyEnforcer: $policyEnforcer,
            maxResolvedIncludes: 2,
        );

        $cappedReq = $harness->psr17
            ->createServerRequest('GET', '/api/v1/content/node/article/art_body_1')
            ->withQueryParams(['include' => 'tags'])
            ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, $this->adminContext('capped')->actor)
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_body_1',
            ]);

        $cappedRes = $cappedController->get($cappedReq);
        self::assertSame(200, $cappedRes->getStatusCode());
        $cappedJson = TestApiHarness::decodeJson($cappedRes);
        self::assertCount(2, TestApiHarness::arr($cappedJson['included']));
    }

    public function testCreatePercentEncodesReservedCharactersInLocationAndSelfLink(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);
        $adminToken = $harness->issueToken('admin_token', ['*']);

        $customId = 'art 1/2?q=3#frag';
        $res = $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'id' => $customId,
            'fields' => ['title' => 'Encoded ID', 'slug' => 'encoded-id'],
        ]);

        self::assertSame(201, $res->getStatusCode());
        $expectedPath = '/api/v1/content/node/article/art%201%2F2%3Fq%3D3%23frag';
        self::assertSame($expectedPath, $res->getHeaderLine('Location'));
        $json = TestApiHarness::decodeJson($res);
        self::assertSame($expectedPath, TestApiHarness::arr($json['links'])['self']);
        self::assertSame($customId, TestApiHarness::arr($json['data'])['id']);
    }

    public function testPatchRelationshipsLogMessagesValidationMismatchesAndSingleRevisionWrongBundle(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);
        $this->seedAlternativeScopeBundles($harness);
        $adminToken = $harness->issueToken('admin_token', ['*']);

        self::assertSame(201, $harness->request('POST', '/api/v1/content/profile/author', $adminToken, [
            'id' => 'auth_1',
            'fields' => ['display_name' => 'Author One'],
        ])->getStatusCode());
        self::assertSame(201, $harness->request('POST', '/api/v1/content/taxonomy/tag', $adminToken, [
            'id' => 'tag_1',
            'fields' => ['label' => 'Tag One'],
        ])->getStatusCode());

        // 1. Create with top-level log_message, then PATCH combining attributes + relationships with meta.log_message,
        //    then PATCH clearing relationship with null + meta.logMessage -> verify all persisted log messages in /revisions
        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, [
            'id' => 'art_rel_1',
            'fields' => ['title' => 'Initial', 'slug' => 'initial'],
            'log_message' => 'Initial create log',
        ])->getStatusCode());

        $patchCombined = $harness->request('PATCH', '/api/v1/content/node/article/art_rel_1', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_rel_1',
                'attributes' => ['title' => 'Updated Title'],
                'relationships' => [
                    'author' => ['data' => ['type' => 'profile--author', 'id' => 'auth_1']],
                    'tags' => ['data' => [['type' => 'taxonomy--tag', 'id' => 'tag_1']]],
                ],
            ],
            'meta' => ['log_message' => 'Combined patch log'],
        ]);
        self::assertSame(200, $patchCombined->getStatusCode());
        $patchedAttrs = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($patchCombined)['data'])['attributes']);
        self::assertSame('Updated Title', $patchedAttrs['title']);
        self::assertSame('auth_1', $patchedAttrs['author']);
        self::assertSame(['tag_1'], $patchedAttrs['tags']);

        $patchNullRel = $harness->request('PATCH', '/api/v1/content/node/article/art_rel_1', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_rel_1',
                'relationships' => [
                    'author' => ['data' => null],
                ],
            ],
            'meta' => ['logMessage' => 'CamelCase log message'],
        ]);
        self::assertSame(200, $patchNullRel->getStatusCode());
        self::assertArrayNotHasKey('author', TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($patchNullRel)['data'])['attributes']));

        $revisionsRes = $harness->request('GET', '/api/v1/content/node/article/art_rel_1/revisions', $adminToken);
        self::assertSame(200, $revisionsRes->getStatusCode());
        $logMessages = array_map(
            static fn(mixed $rev): mixed => TestApiHarness::arr(TestApiHarness::arr($rev)['attributes'])['log_message'] ?? null,
            TestApiHarness::arr(TestApiHarness::decodeJson($revisionsRes)['data']),
        );
        self::assertSame(['CamelCase log message', 'Combined patch log', 'Initial create log'], $logMessages);

        // 2. Single-revision entity accessed via wrong bundle on /revisions -> 404 (kills $index === 0 mutation)
        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/page', $adminToken, [
            'id' => 'page_single_rev',
            'fields' => ['title' => 'Single Revision Page'],
        ])->getStatusCode());
        self::assertSame(404, $harness->request('GET', '/api/v1/content/node/article/page_single_rev/revisions', $adminToken)->getStatusCode());

        // 3. PATCH mismatched data.type, transition mismatched data.type & data.id, and malformed data.relationships -> 422
        $validationCases = [
            'PATCH mismatched data.type' => [
                'PATCH',
                '/api/v1/content/node/article/art_rel_1',
                ['data' => ['type' => 'node--page', 'attributes' => ['title' => 'Bad']]],
                'data.type',
                'const',
            ],
            'Transition mismatched data.type' => [
                'POST',
                '/api/v1/content/node/article/art_rel_1/transitions',
                ['data' => ['type' => 'node--page', 'attributes' => ['state' => 'published']]],
                'data.type',
                'const',
            ],
            'Transition mismatched data.id' => [
                'POST',
                '/api/v1/content/node/article/art_rel_1/transitions',
                ['data' => ['type' => 'node--article', 'id' => 'other_id', 'attributes' => ['state' => 'published']]],
                'data.id',
                'const',
            ],
            'Relationship missing data member' => [
                'PATCH',
                '/api/v1/content/node/article/art_rel_1',
                ['data' => ['relationships' => ['author' => ['links' => []]]]],
                'data.relationships.author',
                'required',
            ],
            'Relationship to-one blank id' => [
                'PATCH',
                '/api/v1/content/node/article/art_rel_1',
                ['data' => ['relationships' => ['author' => ['data' => ['type' => 'profile--author', 'id' => '   ']]]]],
                'data.relationships.author.data.id',
                'type',
            ],
            'Relationship to-many malformed item' => [
                'PATCH',
                '/api/v1/content/node/article/art_rel_1',
                ['data' => ['relationships' => ['tags' => ['data' => [['type' => 'taxonomy--tag', 'id' => '']]]]]],
                'data.relationships.tags.data.0.id',
                'type',
            ],
            'Relationship scalar data' => [
                'PATCH',
                '/api/v1/content/node/article/art_rel_1',
                ['data' => ['relationships' => ['author' => ['data' => 'auth_1']]]],
                'data.relationships.author.data',
                'type',
            ],
        ];

        foreach ($validationCases as $label => [$method, $uri, $payload, $expectedPath, $expectedKeyword]) {
            $res = $harness->request($method, $uri, $adminToken, $payload);
            self::assertSame(422, $res->getStatusCode(), $label);
            $errors = TestApiHarness::arr(TestApiHarness::decodeJson($res)['errors']);
            self::assertSame($expectedPath, TestApiHarness::arr($errors[0])['path'], $label);
            self::assertSame($expectedKeyword, TestApiHarness::arr($errors[0])['keyword'], $label);
        }
    }

    private function assertScopedNotFoundResponse(ResponseInterface $response, string $forbiddenLeakNeedle): void
    {
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $json = TestApiHarness::decodeJson($response);
        self::assertSame(ProblemType::NOT_FOUND, $json['type']);
        self::assertSame('Not Found', $json['title']);
        self::assertSame(404, $json['status']);
        $detail = TestApiHarness::str($json['detail']);
        self::assertStringNotContainsString($forbiddenLeakNeedle, $detail);
    }

    public function testFilterErrorContainingAlreadyExistsReturns422WhileDuplicateEntityCreateReturns409(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);
        $adminToken = $harness->issueToken('content_admin', ['*']);

        // Seed an entity first so filter evaluation runs against stored rows and duplicate-ID creation can be verified
        $payload = [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_duplicate_id',
                'attributes' => [
                    'title' => 'First',
                    'slug' => 'first',
                ],
            ],
        ];
        self::assertSame(201, $harness->request('POST', '/api/v1/content/node/article', $adminToken, $payload)->getStatusCode());

        // Filter operator containing "already exists" must return 422 Problem Details, not 409
        $badFilterOp = $harness->request(
            'GET',
            '/api/v1/content/node/article?filter[title][already%20exists]=1',
            $adminToken,
        );
        self::assertSame(422, $badFilterOp->getStatusCode());
        self::assertSame('application/problem+json', $badFilterOp->getHeaderLine('Content-Type'));
        $badFilterJson = TestApiHarness::decodeJson($badFilterOp);
        self::assertSame('Unprocessable Content', $badFilterJson['title']);
        self::assertStringContainsString('already exists', TestApiHarness::str($badFilterJson['detail']));

        // Duplicate-ID entity creation must still return 409 Conflict
        $duplicateRes = $harness->request('POST', '/api/v1/content/node/article', $adminToken, $payload);
        self::assertSame(409, $duplicateRes->getStatusCode());
        self::assertSame('application/problem+json', $duplicateRes->getHeaderLine('Content-Type'));
        self::assertSame('Conflict', TestApiHarness::decodeJson($duplicateRes)['title']);
    }

    public function testGetAndRevisionsPreserveSameBundle403AndAnonymousNullPolicyEnforcer401(): void
    {
        $harness = new TestApiHarness();
        $responder = $harness->kernel->container()->get(ApiResponder::class);
        self::assertInstanceOf(ApiResponder::class, $responder);
        $actor = TestApiHarness::systemActor('abac_actor');
        $allowAll = new AllowAllPolicyEnforcer();

        $makeDenyingBus = static function (string $opName, array $requiredPermissions): OperationBus {
            /** @var list<string> $requiredPermissions */
            $op = new readonly class ($opName, $requiredPermissions) implements OperationInterface {
                /**
                 * @param list<string> $requiredPermissions
                 */
                public function __construct(
                    private string $opName,
                    private array $requiredPermissions,
                ) {}

                public function metadata(): OperationMetadata
                {
                    return new OperationMetadata(
                        name: $this->opName,
                        description: 'Stub denying operation',
                        inputSchema: ['type' => 'object'],
                        outputSchema: ['type' => 'object'],
                        requiredPermissions: [],
                        mutatesState: false,
                        supportsDryRun: false,
                    );
                }

                public function execute(array $input, ExecutionContext $context): OperationResult
                {
                    throw new AuthorizationException(
                        message: 'Denied by ABAC policy.',
                        operation: $this->opName,
                        requiredPermissions: $this->requiredPermissions,
                    );
                }
            };

            $registry = new OperationRegistry();
            $registry->register($op);

            return new OperationBus(
                registry: $registry,
                policyEnforcer: new AllowAllPolicyEnforcer(),
                schemaValidator: new JsonSchemaValidator(),
                auditLogger: new NullAuditLogger(),
            );
        };

        $makeRequest = static function (bool $anonymous) use ($harness, $actor): ServerRequestInterface {
            $req = $harness->psr17
                ->createServerRequest('GET', '/api/v1/content/node/article/ent_1')
                ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, [
                    'entity_type' => 'node',
                    'bundle' => 'article',
                    'id' => 'ent_1',
                ])
                ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, $actor);

            return $anonymous ? $req->withAttribute(ApiResponder::ANONYMOUS_ATTRIBUTE, true) : $req;
        };

        // 1. Same-bundle ABAC denial (read, read_published, or empty requiredPermissions) with policyEnforcer !== null MUST preserve 403
        foreach ([
            'same-bundle read' => ['entity.node.article.read'],
            'same-bundle read_published' => ['entity.node.article.read_published'],
            'empty required permissions' => [],
        ] as $label => $perms) {
            $getController = new ContentController(
                operationBus: $makeDenyingBus('entity.get', $perms),
                queryParser: new QueryParser(),
                serializer: new ResourceSerializer(),
                responder: $responder,
                policyEnforcer: $allowAll,
            );
            $getRes = $getController->get($makeRequest(anonymous: false));
            self::assertSame(403, $getRes->getStatusCode(), 'get() ' . $label);

            $revController = new ContentController(
                operationBus: $makeDenyingBus('entity.revisions', $perms),
                queryParser: new QueryParser(),
                serializer: new ResourceSerializer(),
                responder: $responder,
                policyEnforcer: $allowAll,
            );
            $revRes = $revController->revisions($makeRequest(anonymous: false));
            self::assertSame(403, $revRes->getStatusCode(), 'revisions() ' . $label);
        }

        // 2. Cross-bundle denial with policyEnforcer: null preserves 403 for authenticated callers (never masks as 404 without enforcer)
        $nullPolicyGet = new ContentController(
            operationBus: $makeDenyingBus('entity.get', ['entity.media.article.read']),
            queryParser: new QueryParser(),
            serializer: new ResourceSerializer(),
            responder: $responder,
            policyEnforcer: null,
        );
        self::assertSame(403, $nullPolicyGet->get($makeRequest(anonymous: false))->getStatusCode());

        $nullPolicyRev = new ContentController(
            operationBus: $makeDenyingBus('entity.revisions', ['entity.media.article.read']),
            queryParser: new QueryParser(),
            serializer: new ResourceSerializer(),
            responder: $responder,
            policyEnforcer: null,
        );
        self::assertSame(403, $nullPolicyRev->revisions($makeRequest(anonymous: false))->getStatusCode());

        // 3. Anonymous denial with policyEnforcer: null returns 401 with WWW-Authenticate: Bearer
        $anonNullPolicyRes = $nullPolicyGet->get($makeRequest(anonymous: true));
        self::assertSame(401, $anonNullPolicyRes->getStatusCode());
        self::assertSame('Bearer', $anonNullPolicyRes->getHeaderLine('WWW-Authenticate'));

        // 4. Cross-bundle denial with policyEnforcer !== null masks as 404 for both get() and revisions()
        $crossBundleGet = new ContentController(
            operationBus: $makeDenyingBus('entity.get', ['entity.media.article.read']),
            queryParser: new QueryParser(),
            serializer: new ResourceSerializer(),
            responder: $responder,
            policyEnforcer: $allowAll,
        );
        self::assertSame(404, $crossBundleGet->get($makeRequest(anonymous: false))->getStatusCode());
        self::assertSame(404, $crossBundleGet->get($makeRequest(anonymous: true))->getStatusCode());

        $crossBundleRev = new ContentController(
            operationBus: $makeDenyingBus('entity.revisions', ['entity.media.article.read']),
            queryParser: new QueryParser(),
            serializer: new ResourceSerializer(),
            responder: $responder,
            policyEnforcer: $allowAll,
        );
        self::assertSame(404, $crossBundleRev->revisions($makeRequest(anonymous: false))->getStatusCode());
    }

    public function testMaxResolvedIncludesBoundaryOneAndIncludeResolver64CharIdAndValidationException(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);
        $container = $harness->kernel->container();
        $queryParser = $container->get(QueryParserInterface::class);
        $serializer = $container->get(ResourceSerializerInterface::class);
        $responder = $container->get(ApiResponder::class);
        $schemaRegistry = $container->get(EntitySchemaRegistryInterface::class);
        $policyEnforcer = $container->get(PolicyEnforcerInterface::class);
        assert($queryParser instanceof QueryParserInterface);
        assert($serializer instanceof ResourceSerializerInterface);
        assert($responder instanceof ApiResponder);
        assert($schemaRegistry instanceof EntitySchemaRegistryInterface);
        assert($policyEnforcer instanceof PolicyEnforcerInterface);

        // 1. ContentController accepts $maxResolvedIncludes = 1 boundary and resolves at most 1 include
        $exact64Id = str_repeat('a', 64);
        $ctx = $this->adminContext('seed-boundary-includes');
        $harness->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'profile',
            'bundle' => 'author',
            'id' => $exact64Id,
            'state' => 'published',
            'fields' => ['display_name' => 'Author 64'],
        ], $ctx));
        $harness->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'taxonomy',
            'bundle' => 'tag',
            'id' => 'tag_second',
            'state' => 'published',
            'fields' => ['label' => 'Second Tag'],
        ], $ctx));
        $harness->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'node',
            'bundle' => 'article',
            'id' => 'art_boundary_64',
            'state' => 'published',
            'fields' => [
                'title' => 'Boundary 64',
                'slug' => 'boundary-64',
                'author' => $exact64Id,
                'tags' => ['tag_second'],
            ],
        ], $ctx));

        $capOneController = new ContentController(
            operationBus: $harness->operationBus,
            queryParser: $queryParser,
            serializer: $serializer,
            responder: $responder,
            schemaRegistry: $schemaRegistry,
            policyEnforcer: $policyEnforcer,
            maxResolvedIncludes: 1,
        );

        $req = $harness->psr17
            ->createServerRequest('GET', '/api/v1/content/node/article/art_boundary_64')
            ->withQueryParams(['include' => 'author,tags'])
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_boundary_64',
            ])
            ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, TestApiHarness::systemActor());

        $capOneRes = $capOneController->get($req);
        self::assertSame(200, $capOneRes->getStatusCode());
        $capOneJson = TestApiHarness::decodeJson($capOneRes);
        $capOneIncluded = TestApiHarness::arr($capOneJson['included']);
        // Exact 64-char ID is resolved, and the 2nd include is capped at maxResolvedIncludes = 1
        self::assertCount(1, $capOneIncluded);
        self::assertSame($exact64Id, TestApiHarness::arr($capOneIncluded[0])['id']);

        // 2. IncludeResolver skips 65-char IDs without calling entity.get and catches ValidationException gracefully
        $stubGetOp = new class implements OperationInterface {
            /** @var list<string> */
            public array $calls = [];

            public function metadata(): OperationMetadata
            {
                return new OperationMetadata(
                    name: 'entity.get',
                    description: 'Stub entity.get for IncludeResolver tests',
                    inputSchema: ['type' => 'object'],
                    outputSchema: ['type' => 'object'],
                    requiredPermissions: [],
                    mutatesState: false,
                    supportsDryRun: false,
                );
            }

            public function execute(array $input, ExecutionContext $context): OperationResult
            {
                $id = is_string($input['id'] ?? null) ? $input['id'] : '';
                $this->calls[] = $id;

                throw ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('id', 'Invalid entity ID format.', 'pattern')]),
                );
            }
        };

        $registry = new OperationRegistry();
        $registry->register($stubGetOp);
        $stubBus = new OperationBus(
            registry: $registry,
            policyEnforcer: new AllowAllPolicyEnforcer(),
            schemaValidator: new JsonSchemaValidator(),
            auditLogger: new NullAuditLogger(),
        );

        $resolver = new IncludeResolver(
            operationBus: $stubBus,
            serializer: new ResourceSerializer(),
            schemaRegistry: null,
            maxResolvedIncludes: 10,
        );

        $over64Id = str_repeat('b', 65);
        $now = new DateTimeImmutable('2026-12-12T00:00:00+00:00');
        $record = new EntityRecord(
            id: 'art_inc_stub',
            entityType: 'node',
            bundle: 'article',
            revisionId: 'rev_1',
            state: WorkflowState::Published,
            fields: [
                'over_limit' => $over64Id,
                'invalid_ref' => 'bad_id_triggers_validation',
                'invalid_list' => ['bad_id_triggers_validation', $over64Id],
            ],
            createdAt: $now,
            updatedAt: $now,
            createdBy: 'usr_1',
            updatedBy: 'usr_1',
        );

        [$rels, $included] = $resolver->resolve(
            records: [$record],
            query: new ApiQuery(include: ['over_limit', 'invalid_ref', 'invalid_list']),
            context: $this->adminContext('inc-validation-test'),
        );

        self::assertSame([], $rels);
        self::assertSame([], $included);
        // 65-char ID was never passed to operationBus; invalid_ref was attempted once and cached as null
        self::assertSame(['bad_id_triggers_validation'], $stubGetOp->calls);
    }

    public function testBundlePolicyChecksPassSnakeCaseContextKeys(): void
    {
        $harness = new TestApiHarness();
        $this->seedContentSchema($harness);

        $ctx = $this->adminContext('seed-policy-ctx');
        $harness->operationBus->execute(new OperationRequest('entity.create', [
            'entity_type' => 'node',
            'bundle' => 'article',
            'id' => 'art_policy_ctx',
            'state' => 'published',
            'fields' => ['title' => 'Policy Context', 'slug' => 'policy-context'],
        ], $ctx));

        $recordingPolicy = new class implements PolicyEnforcerInterface {
            /** @var list<array{operation: string, permissions: list<string>, context: array<string, mixed>}> */
            public array $calls = [];

            public function assertAllowed(
                ActorInterface $actor,
                string $operation,
                array $requiredPermissions,
                array $context = [],
            ): void {
                $this->calls[] = [
                    'operation' => $operation,
                    'permissions' => $requiredPermissions,
                    'context' => $context,
                ];
            }
        };

        $responder = $harness->kernel->container()->get(ApiResponder::class);
        self::assertInstanceOf(ApiResponder::class, $responder);

        $controller = new ContentController(
            operationBus: $harness->operationBus,
            queryParser: new QueryParser(),
            serializer: new ResourceSerializer(),
            responder: $responder,
            policyEnforcer: $recordingPolicy,
        );

        $baseReq = $harness->psr17
            ->createServerRequest('GET', '/api/v1/content/node/article/art_policy_ctx')
            ->withAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE, [
                'entity_type' => 'node',
                'bundle' => 'article',
                'id' => 'art_policy_ctx',
            ])
            ->withAttribute(ApiResponder::ACTOR_ATTRIBUTE, TestApiHarness::systemActor())
            ->withHeader('X-Correlation-Id', 'corr-policy-1');

        self::assertSame(200, $controller->get($baseReq)->getStatusCode());
        self::assertSame(200, $controller->revisions($baseReq)->getStatusCode());

        self::assertCount(2, $recordingPolicy->calls);
        self::assertSame([
            'entity_type' => 'node',
            'bundle' => 'article',
            'dry_run' => false,
            'correlation_id' => 'corr-policy-1',
        ], $recordingPolicy->calls[0]['context']);
        self::assertSame([
            'entity_type' => 'node',
            'bundle' => 'article',
            'dry_run' => false,
            'correlation_id' => 'corr-policy-1',
        ], $recordingPolicy->calls[1]['context']);
    }

    public function testAnyOfMultiFieldSearchCombinedAndFiltersVisibilityRejectionAndBounds(): void
    {
        $harness = new TestApiHarness();
        $ctx = $this->adminContext('seed-any-of');

        foreach ([
            ['entity_type.create', ['id' => 'botany', 'label' => 'Botany']],
            ['bundle.create', ['entity_type' => 'botany', 'id' => 'plant', 'label' => 'Plant', 'default_state' => 'published']],
            ['field_storage.create', ['entity_type' => 'botany', 'name' => 'common_name', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'botany', 'name' => 'scientific_name', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'botany', 'name' => 'category', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'botany', 'name' => 'internal_notes', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'botany', 'bundle' => 'plant', 'field_name' => 'common_name', 'label' => 'Common Name', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'botany', 'bundle' => 'plant', 'field_name' => 'scientific_name', 'label' => 'Scientific Name', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'botany', 'bundle' => 'plant', 'field_name' => 'category', 'label' => 'Category', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'botany', 'bundle' => 'plant', 'field_name' => 'internal_notes', 'label' => 'Internal Notes', 'required' => false, 'api_visible' => false]],
            ['entity.create', ['entity_type' => 'botany', 'bundle' => 'plant', 'id' => 'pl_red_oak', 'state' => 'published', 'fields' => ['common_name' => 'Red Oak', 'scientific_name' => 'Quercus rubra', 'category' => 'tree', 'internal_notes' => 'secret-alpha']]],
            ['entity.create', ['entity_type' => 'botany', 'bundle' => 'plant', 'id' => 'pl_cork', 'state' => 'published', 'fields' => ['common_name' => 'Cork Bark', 'scientific_name' => 'Quercus suber', 'category' => 'tree', 'internal_notes' => 'secret-beta']]],
            ['entity.create', ['entity_type' => 'botany', 'bundle' => 'plant', 'id' => 'pl_oak_fern', 'state' => 'published', 'fields' => ['common_name' => 'Oak Fern', 'scientific_name' => 'Gymnocarpium dryopteris', 'category' => 'fern', 'internal_notes' => 'secret-gamma']]],
            ['entity.create', ['entity_type' => 'botany', 'bundle' => 'plant', 'id' => 'pl_scots_pine', 'state' => 'draft', 'fields' => ['common_name' => 'Scots Pine', 'scientific_name' => 'Pinus sylvestris', 'category' => 'tree', 'internal_notes' => 'secret-delta']]],
        ] as [$op, $input]) {
            $harness->operationBus->execute(new OperationRequest($op, $input, $ctx));
        }

        $adminToken = $harness->issueToken('botany_admin', ['*']);
        $noReadToken = $harness->issueToken('botany_no_read', ['entity.node.article.read']);

        // 1. Multi-field OR search across common_name and scientific_name with sort + pagination
        $orSearch = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?filter[any_of][0][common_name][contains]=oak&filter[any_of][1][scientific_name][contains]=quercus&sort=common_name&page[limit]=2&page[offset]=0',
            $adminToken,
        );
        self::assertSame(200, $orSearch->getStatusCode());
        $orJson = TestApiHarness::decodeJson($orSearch);
        self::assertSame(3, TestApiHarness::arr($orJson['meta'])['total']);
        self::assertSame(['pl_cork', 'pl_oak_fern'], array_column(TestApiHarness::arr($orJson['data']), 'id'));
        self::assertStringContainsString('filter%5Bany_of%5D%5B0%5D%5Bcommon_name%5D%5Bcontains%5D=oak', TestApiHarness::str(TestApiHarness::arr($orJson['links'])['next']));

        // 2. Combined top-level AND (category=tree) + any_of OR excludes Oak Fern (category=fern) and includes matching trees
        $combined = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?filter[category]=tree&filter[any_of][0][common_name][contains]=oak&filter[any_of][1][scientific_name][contains]=pinus&sort=common_name',
            $adminToken,
        );
        self::assertSame(200, $combined->getStatusCode());
        $combinedJson = TestApiHarness::decodeJson($combined);
        self::assertSame(2, TestApiHarness::arr($combinedJson['meta'])['total']);
        self::assertSame(['pl_red_oak', 'pl_scots_pine'], array_column(TestApiHarness::arr($combinedJson['data']), 'id'));

        // 3. Multi-field AND within a single any_of branch combined with another branch
        $multiFieldBranch = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?filter[any_of][0][category]=tree&filter[any_of][0][common_name][contains]=oak&filter[any_of][1][scientific_name][contains]=suber&sort=common_name',
            $adminToken,
        );
        self::assertSame(200, $multiFieldBranch->getStatusCode());
        $multiFieldJson = TestApiHarness::decodeJson($multiFieldBranch);
        self::assertSame(['pl_cork', 'pl_red_oak'], array_column(TestApiHarness::arr($multiFieldJson['data']), 'id'));

        // 4. api_visible: false field inside any_of branch (with no top-level filter/sort) -> 422 Problem Details
        $hiddenBranch0 = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?filter[any_of][0][internal_notes][contains]=secret',
            $adminToken,
        );
        self::assertSame(422, $hiddenBranch0->getStatusCode());
        self::assertSame('application/problem+json', $hiddenBranch0->getHeaderLine('Content-Type'));
        $hidden0Json = TestApiHarness::decodeJson($hiddenBranch0);
        self::assertSame(ProblemType::VALIDATION_ERROR, $hidden0Json['type']);
        $hidden0Errors = TestApiHarness::arr($hidden0Json['errors']);
        self::assertCount(1, $hidden0Errors);
        self::assertSame('filter.any_of.0.internal_notes', TestApiHarness::arr($hidden0Errors[0])['path']);

        $hiddenBranch1 = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?filter[any_of][0][common_name][contains]=oak&filter[any_of][1][internal_notes][contains]=secret',
            $adminToken,
        );
        self::assertSame(422, $hiddenBranch1->getStatusCode());
        $hidden1Errors = TestApiHarness::arr(TestApiHarness::decodeJson($hiddenBranch1)['errors']);
        self::assertSame('filter.any_of.1.internal_notes', TestApiHarness::arr($hidden1Errors[0])['path']);

        // Unauthorized authenticated caller probing hidden field in any_of gets 403 (never leaks field existence via 422)
        $forbiddenProbe = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?filter[any_of][0][internal_notes][contains]=secret',
            $noReadToken,
        );
        self::assertSame(403, $forbiddenProbe->getStatusCode());

        // 5. Exceeding branch limit (> 10 branches) -> 422 Problem Details
        $elevenParts = [];
        for ($i = 0; $i < 11; $i++) {
            $elevenParts[] = sprintf('filter[any_of][%d][common_name]=item_%d', $i, $i);
        }
        $tooManyBranches = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?' . implode('&', $elevenParts),
            $adminToken,
        );
        self::assertSame(422, $tooManyBranches->getStatusCode());
        $tooManyJson = TestApiHarness::decodeJson($tooManyBranches);
        self::assertSame(ProblemType::VALIDATION_ERROR, $tooManyJson['type']);
        self::assertSame('filter.any_of', TestApiHarness::arr(TestApiHarness::arr($tooManyJson['errors'])[0])['path']);

        // 6. Nested any_of -> 422 Problem Details
        $nestedAnyOf = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?filter[any_of][0][any_of][0][common_name]=Red+Oak',
            $adminToken,
        );
        self::assertSame(422, $nestedAnyOf->getStatusCode());
        $nestedErrors = TestApiHarness::arr(TestApiHarness::decodeJson($nestedAnyOf)['errors']);
        self::assertSame('filter.any_of.0.any_of', TestApiHarness::arr($nestedErrors[0])['path']);

        // 7. Top-level ?any_of[0][...]=... -> 422 with actionable hint
        $topLevelAnyOf = $harness->request(
            'GET',
            '/api/v1/content/botany/plant?any_of[0][common_name]=Red+Oak',
            $adminToken,
        );
        self::assertSame(422, $topLevelAnyOf->getStatusCode());
        $topLevelErrors = TestApiHarness::arr(TestApiHarness::decodeJson($topLevelAnyOf)['errors']);
        self::assertSame('any_of', TestApiHarness::arr($topLevelErrors[0])['path']);
        self::assertStringContainsString('filter[any_of][0][...]', TestApiHarness::str(TestApiHarness::arr($topLevelErrors[0])['message']));
    }

    private function seedAlternativeScopeBundles(TestApiHarness $harness): void
    {
        $ctx = $this->adminContext('seed-alt-scope-bundles');
        $ops = [
            ['bundle.create', ['entity_type' => 'node', 'id' => 'page', 'label' => 'Page', 'default_state' => 'draft']],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'page', 'field_name' => 'title', 'label' => 'Title', 'required' => true]],

            ['entity_type.create', ['id' => 'media', 'label' => 'Media']],
            ['bundle.create', ['entity_type' => 'media', 'id' => 'article', 'label' => 'Media Article', 'default_state' => 'draft']],
            ['field_storage.create', ['entity_type' => 'media', 'name' => 'title', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'media', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true]],
        ];

        foreach ($ops as [$op, $input]) {
            $harness->operationBus->execute(new OperationRequest($op, $input, $ctx));
        }
    }

    private function adminContext(string $correlationId): ExecutionContext
    {
        return new ExecutionContext(TestApiHarness::systemActor(), $correlationId);
    }

    private function seedContentSchema(TestApiHarness $harness): void
    {
        $ctx = new ExecutionContext(TestApiHarness::systemActor(), 'seed-corr');
        $ops = [
            ['entity_type.create', ['id' => 'node', 'label' => 'Node']],
            ['bundle.create', ['entity_type' => 'node', 'id' => 'article', 'label' => 'Article', 'default_state' => 'draft']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'title', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'slug', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'author', 'type' => 'entity_reference', 'settings' => ['target_entity_type' => 'profile', 'target_bundles' => ['author']]]],
            ['field_storage.create', ['entity_type' => 'node', 'name' => 'tags', 'type' => 'entity_reference', 'cardinality' => -1, 'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag']]]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'slug', 'label' => 'Slug', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'author', 'label' => 'Author', 'required' => false]],
            ['field_instance.attach', ['entity_type' => 'node', 'bundle' => 'article', 'field_name' => 'tags', 'label' => 'Tags', 'required' => false]],

            ['entity_type.create', ['id' => 'profile', 'label' => 'Profile']],
            ['bundle.create', ['entity_type' => 'profile', 'id' => 'author', 'label' => 'Author', 'default_state' => 'published']],
            ['field_storage.create', ['entity_type' => 'profile', 'name' => 'display_name', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'profile', 'bundle' => 'author', 'field_name' => 'display_name', 'label' => 'Display Name', 'required' => true]],

            ['entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy']],
            ['bundle.create', ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag', 'default_state' => 'published']],
            ['field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'label', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'label', 'label' => 'Label', 'required' => true]],
        ];

        foreach ($ops as [$op, $input]) {
            $harness->operationBus->execute(new OperationRequest($op, $input, $ctx));
        }
    }
}
