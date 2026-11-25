<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Security\ActorType;
use PHPUnit\Framework\TestCase;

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
        self::assertTrue($dryMeta['dryRun']);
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
        self::assertFalse($createdMeta['dryRun']);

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
        self::assertTrue(TestApiHarness::arr($dryPatchJson['meta'])['dryRun']);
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
        self::assertFalse(TestApiHarness::arr($livePatchJson['meta'])['dryRun']);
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
        self::assertTrue(TestApiHarness::arr($dryTransitionJson['meta'])['dryRun']);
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
        self::assertSame(4, TestApiHarness::arr($revJson['meta'])['count']);
        self::assertSame('entity-revision', TestApiHarness::arr($revData[0])['type']);
        self::assertSame('archived', TestApiHarness::arr(TestApiHarness::arr($revData[0])['attributes'])['state']);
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
        self::assertTrue($dryDeleteMeta['dryRun']);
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

        // Delete tag_temp to produce a dangling reference on art_inc_2
        self::assertSame(200, $harness->request('DELETE', '/api/v1/content/taxonomy/tag/tag_temp', $adminToken)->getStatusCode());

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

        // List deduplicates shared author across art_inc_1 & art_inc_2, skips dangling tag_temp
        $allowedList = $harness->request(
            'GET',
            '/api/v1/content/node/article?include=author,tags',
            $articleAndAuthorReader,
        );
        self::assertSame(200, $allowedList->getStatusCode());
        $listJson = TestApiHarness::decodeJson($allowedList);
        self::assertCount(3, TestApiHarness::arr($listJson['included']));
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

        $ctx = new ExecutionContext($systemActor, 'seed-display-label');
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

        // 1. POST create person -> meta.displayLabel reflects composite template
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
        self::assertSame('Ada Lovelace', TestApiHarness::arr($personData['meta'])['displayLabel']);

        // 2. POST create article referencing person_ada -> meta.displayLabel resolves composite template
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
        self::assertSame('Analytical Engine (draft)', TestApiHarness::arr($articleCreateData['meta'])['displayLabel']);

        // 3. GET single with ?include=author and sparse fieldsets -> both primary and included preserve meta.displayLabel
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
        self::assertSame('Analytical Engine (draft)', TestApiHarness::arr($singleData['meta'])['displayLabel']);
        self::assertCount(1, $singleIncluded);
        $includedPerson = TestApiHarness::arr($singleIncluded[0]);
        self::assertSame(['first_name' => 'Ada'], $includedPerson['attributes']);
        self::assertSame('Ada Lovelace', TestApiHarness::arr($includedPerson['meta'])['displayLabel']);

        // 4. GET collection with ?include=author and sparse fieldsets -> both primary and included preserve meta.displayLabel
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
        self::assertSame('Analytical Engine (draft)', TestApiHarness::arr($listItem['meta'])['displayLabel']);
        self::assertCount(1, $listIncluded);
        $listIncludedPerson = TestApiHarness::arr($listIncluded[0]);
        self::assertSame(['last_name' => 'Lovelace'], $listIncludedPerson['attributes']);
        self::assertSame('Ada Lovelace', TestApiHarness::arr($listIncludedPerson['meta'])['displayLabel']);

        // 5. PATCH updates fields -> meta.displayLabel reflects updated composite label
        $patchRes = $harness->request('PATCH', '/api/v1/content/node/article/art_ada', $adminToken, [
            'data' => [
                'type' => 'node--article',
                'id' => 'art_ada',
                'attributes' => ['title' => 'Notes on Engine'],
            ],
        ]);
        self::assertSame(200, $patchRes->getStatusCode());
        $patchData = TestApiHarness::arr(TestApiHarness::decodeJson($patchRes)['data']);
        self::assertSame('Notes on Engine (draft)', TestApiHarness::arr($patchData['meta'])['displayLabel']);

        // 6. POST .../transitions -> meta.displayLabel reflects updated workflow state
        $transitionRes = $harness->request('POST', '/api/v1/content/node/article/art_ada/transitions', $adminToken, [
            'state' => 'published',
        ]);
        self::assertSame(200, $transitionRes->getStatusCode());
        $transitionData = TestApiHarness::arr(TestApiHarness::decodeJson($transitionRes)['data']);
        self::assertSame('Notes on Engine (published)', TestApiHarness::arr($transitionData['meta'])['displayLabel']);
    }

    private function seedContentSchema(TestApiHarness $harness): void
    {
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

        $ctx = new ExecutionContext($systemActor, 'seed-corr');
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
