<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\User\Contract\RoleRepositoryInterface;
use PhrameCms\User\Model\Role;
use PhrameCms\User\Security\AuthenticatedActor;
use PHPUnit\Framework\TestCase;

final class PublicReadApiTest extends TestCase
{
    public function testAnonymousPublishedReadRedactionIncludesCachingAndDenyByDefault(): void
    {
        $harness = new TestApiHarness();
        $this->seedSchemaAndContent($harness);

        $roles = $harness->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);

        $adminToken = $harness->issueToken('admin_token', ['*']);
        $revokedIssued = $harness->tokenManager->issue('revoked_token', ['*']);
        $harness->tokenManager->revoke($revokedIssued->token->id);

        // 1. Default empty role_anonymous -> GET list and single MUST return 401 Unauthorized
        $roles->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            label: 'Anonymous',
            permissions: [],
        ));

        $privateList = $harness->request('GET', '/api/v1/content/content/article');
        self::assertSame(401, $privateList->getStatusCode());
        self::assertSame('application/problem+json', $privateList->getHeaderLine('Content-Type'));
        self::assertSame('Bearer', $privateList->getHeaderLine('WWW-Authenticate'));

        $privateGet = $harness->request('GET', '/api/v1/content/content/article/art_pub_1');
        self::assertSame(401, $privateGet->getStatusCode());
        self::assertSame('application/problem+json', $privateGet->getHeaderLine('Content-Type'));
        self::assertSame('Bearer', $privateGet->getHeaderLine('WWW-Authenticate'));

        // Empty role_anonymous + nonexistent ID MUST also return 401 (no entity ID existence oracle!)
        $privateGetMissing = $harness->request('GET', '/api/v1/content/content/article/art_does_not_exist');
        self::assertSame(401, $privateGetMissing->getStatusCode());
        self::assertSame('Bearer', $privateGetMissing->getHeaderLine('WWW-Authenticate'));

        $privateSecretMissing = $harness->request('GET', '/api/v1/content/internal/secret_bundle/does_not_exist');
        self::assertSame(401, $privateSecretMissing->getStatusCode());
        self::assertSame('Bearer', $privateSecretMissing->getHeaderLine('WWW-Authenticate'));

        // 2. Grant entity.content.article.read_published (+ profile.author + taxonomy.tag) to role_anonymous
        //    Note: internal.secret_bundle is intentionally NOT granted!
        $roles->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            label: 'Anonymous',
            permissions: [
                'entity.content.article.read_published',
                'entity.profile.author.read_published',
                'entity.taxonomy.tag.read_published',
            ],
        ));

        // 2a. GET list returns ONLY published articles; total excludes draft, in_review, archived
        $listRes = $harness->request('GET', '/api/v1/content/content/article');
        self::assertSame(200, $listRes->getStatusCode());
        self::assertSame('application/vnd.api+json', $listRes->getHeaderLine('Content-Type'));
        self::assertSame('public, max-age=60', $listRes->getHeaderLine('Cache-Control'));
        self::assertSame('Authorization, Accept', $listRes->getHeaderLine('Vary'));
        $listEtag = $listRes->getHeaderLine('ETag');
        self::assertMatchesRegularExpression('/\A"[0-9a-f]{64}"\z/', $listEtag);

        $listJson = TestApiHarness::decodeJson($listRes);
        $listData = TestApiHarness::arr($listJson['data']);
        $listMeta = TestApiHarness::arr($listJson['meta']);
        self::assertSame(2, $listMeta['total']);
        self::assertCount(2, $listData);

        $returnedIds = array_column($listData, 'id');
        sort($returnedIds);
        self::assertSame(['art_pub_1', 'art_pub_2'], $returnedIds);

        foreach ($listData as $rawItem) {
            $item = TestApiHarness::arr($rawItem);
            $attrs = TestApiHarness::arr($item['attributes']);
            self::assertSame('published', $attrs['state']);
            self::assertArrayHasKey('title', $attrs);
            self::assertArrayHasKey('created_at', $attrs);
            self::assertArrayHasKey('updated_at', $attrs);
            self::assertArrayNotHasKey('createdAt', $attrs);
            self::assertArrayNotHasKey('updatedAt', $attrs);
            self::assertArrayNotHasKey('created_by', $attrs);
            self::assertArrayNotHasKey('updated_by', $attrs);
            self::assertArrayNotHasKey('createdBy', $attrs);
            self::assertArrayNotHasKey('updatedBy', $attrs);
            self::assertArrayNotHasKey('internal_notes', $attrs);
            self::assertArrayNotHasKey('secret_ref', $attrs);
        }

        // 2b. Sparse fieldsets CANNOT leak created_by, updated_by, or api_visible: false fields
        $sparseRes = $harness->request(
            'GET',
            '/api/v1/content/content/article/art_pub_1?fields[content--article]=title,internal_notes,secret_ref,created_by,updated_by',
        );
        self::assertSame(200, $sparseRes->getStatusCode());
        $sparseAttrs = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($sparseRes)['data'])['attributes']);
        self::assertSame(['title' => 'Published One'], $sparseAttrs);

        // 2c. ETag + If-None-Match -> 304 Not Modified (empty body) on list & single
        $list304 = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'If-None-Match' => $listEtag,
        ]);
        self::assertSame(304, $list304->getStatusCode());
        self::assertSame('', (string) $list304->getBody());
        self::assertSame($listEtag, $list304->getHeaderLine('ETag'));
        self::assertSame('public, max-age=60', $list304->getHeaderLine('Cache-Control'));
        self::assertSame('Authorization, Accept', $list304->getHeaderLine('Vary'));

        // Weak ETag match also returns 304; stale ETag returns 200
        $listWeak304 = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'If-None-Match' => 'W/' . $listEtag,
        ]);
        self::assertSame(304, $listWeak304->getStatusCode());

        $listStale200 = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'If-None-Match' => '"stale-etag"',
        ]);
        self::assertSame(200, $listStale200->getStatusCode());
        self::assertNotSame('', (string) $listStale200->getBody());

        // 2d. GET single published -> 200 + ETag/304; draft / in_review / archived / missing -> 404 (no existence oracle)
        $singlePub = $harness->request('GET', '/api/v1/content/content/article/art_pub_1');
        self::assertSame(200, $singlePub->getStatusCode());
        $singleEtag = $singlePub->getHeaderLine('ETag');
        self::assertMatchesRegularExpression('/\A"[0-9a-f]{64}"\z/', $singleEtag);
        self::assertSame('public, max-age=60', $singlePub->getHeaderLine('Cache-Control'));

        $single304 = $harness->request('GET', '/api/v1/content/content/article/art_pub_1', headers: [
            'If-None-Match' => $singleEtag,
        ]);
        self::assertSame(304, $single304->getStatusCode());
        self::assertSame('', (string) $single304->getBody());

        foreach (['art_draft', 'art_in_review', 'art_archived', 'art_nonexistent', 'sec_pub', 'auth_pub'] as $hiddenId) {
            $res = $harness->request('GET', '/api/v1/content/content/article/' . $hiddenId);
            self::assertSame(404, $res->getStatusCode(), sprintf('Expected 404 for "%s".', $hiddenId));
            self::assertSame('application/problem+json', $res->getHeaderLine('Content-Type'));
        }

        // Probing private bundle with nonexistent ID still returns 401 (no existence oracle across private bundles)
        $privateBundleMissingAfterGrant = $harness->request('GET', '/api/v1/content/internal/secret_bundle/does_not_exist');
        self::assertSame(401, $privateBundleMissingAfterGrant->getStatusCode());
        self::assertSame('Bearer', $privateBundleMissingAfterGrant->getHeaderLine('WWW-Authenticate'));

        // Anonymous filtering or sorting on api_visible: false or redacted actor columns MUST return 422 on public bundle
        // (including combined filter + sort queries where both are non-empty)
        $restrictedAnonymousQueries = [
            '/api/v1/content/content/article?filter[internal_notes][contains]=Confidential',
            '/api/v1/content/content/article?filter[secret_ref]=auth_pub',
            '/api/v1/content/content/article?filter[createdBy][contains]=sys',
            '/api/v1/content/content/article?filter[created_by]=system_seed',
            '/api/v1/content/content/article?filter[updatedBy]=system_seed',
            '/api/v1/content/content/article?filter[updated_by]=system_seed',
            '/api/v1/content/content/article?sort=internal_notes',
            '/api/v1/content/content/article?sort=-createdBy',
            '/api/v1/content/content/article?sort=updated_by',
            '/api/v1/content/content/article?filter[internal_notes][contains]=Confidential&sort=title',
            '/api/v1/content/content/article?filter[title]=Published&sort=-createdBy',
            '/api/v1/content/content/article?filter[createdBy]=system_seed&sort=internal_notes',
        ];
        foreach ($restrictedAnonymousQueries as $restrictedUri) {
            $res = $harness->request('GET', $restrictedUri);
            self::assertSame(422, $res->getStatusCode(), sprintf('Expected 422 for "%s".', $restrictedUri));
            self::assertSame('application/problem+json', $res->getHeaderLine('Content-Type'));
        }

        // Combined restricted filter + restricted sort reports both errors in a single 422 response
        $combinedRestrictedAnon = $harness->request(
            'GET',
            '/api/v1/content/content/article?filter[createdBy]=system_seed&sort=internal_notes',
        );
        self::assertSame(422, $combinedRestrictedAnon->getStatusCode());
        $combinedAnonErrors = TestApiHarness::arr(TestApiHarness::decodeJson($combinedRestrictedAnon)['errors']);
        self::assertCount(2, $combinedAnonErrors);
        self::assertSame('filter.createdBy', TestApiHarness::arr($combinedAnonErrors[0])['path']);
        self::assertSame('sort.0.field', TestApiHarness::arr($combinedAnonErrors[1])['path']);

        // Legitimate combined filter + sort query on public fields succeeds
        $validCombinedAnon = $harness->request('GET', '/api/v1/content/content/article?filter[title]=Published+One&sort=title');
        self::assertSame(200, $validCombinedAnon->getStatusCode());
        self::assertCount(1, TestApiHarness::arr(TestApiHarness::decodeJson($validCombinedAnon)['data']));

        // On a private bundle, anonymous filter/sort probes STILL return 401 (never leak field names via 422)
        $privateBundleFilterProbe = $harness->request('GET', '/api/v1/content/internal/secret_bundle?filter[createdBy]=system_seed');
        self::assertSame(401, $privateBundleFilterProbe->getStatusCode());
        self::assertSame('Bearer', $privateBundleFilterProbe->getHeaderLine('WWW-Authenticate'));

        // 2e. ?filter[state]=draft/in_review/archived rejected with 401 (never 200); ?filter[state]=published succeeds
        foreach (['draft', 'in_review', 'archived'] as $forbiddenState) {
            $stateFilterRes = $harness->request('GET', '/api/v1/content/content/article?filter[state]=' . $forbiddenState);
            self::assertSame(401, $stateFilterRes->getStatusCode());
            self::assertSame('Bearer', $stateFilterRes->getHeaderLine('WWW-Authenticate'));
        }

        $publishedFilterRes = $harness->request('GET', '/api/v1/content/content/article?filter[state]=published');
        self::assertSame(200, $publishedFilterRes->getStatusCode());
        self::assertSame(2, TestApiHarness::arr(TestApiHarness::decodeJson($publishedFilterRes)['meta'])['total']);

        // 2f. ?include=... on anonymous requests:
        //     - art_pub_1 references:
        //       * author: auth_pub (published, public bundle, has api_visible:false private_email) -> INCLUDED & REDACTED
        //       * private_ref: sec_pub (published, PRIVATE bundle) -> OMITTED gracefully
        //       * secret_ref: auth_pub (field itself has api_visible: false!) -> NEVER INCLUDED OR IN RELATIONSHIPS
        //       * tags: [tag_pub, tag_draft] -> ONLY tag_pub included, tag_draft omitted gracefully!
        $incPub1 = $harness->request(
            'GET',
            '/api/v1/content/content/article/art_pub_1?include=author,private_ref,secret_ref,tags',
        );
        self::assertSame(200, $incPub1->getStatusCode());
        $incPub1Json = TestApiHarness::decodeJson($incPub1);
        $incPub1Data = TestApiHarness::arr($incPub1Json['data']);
        $incPub1Rels = TestApiHarness::arr($incPub1Data['relationships']);
        $incPub1Included = TestApiHarness::arr($incPub1Json['included']);

        self::assertArrayHasKey('author', $incPub1Rels);
        self::assertArrayHasKey('tags', $incPub1Rels);
        self::assertArrayNotHasKey('private_ref', $incPub1Rels);
        self::assertArrayNotHasKey('secret_ref', $incPub1Rels);

        $tagsRelData = TestApiHarness::arr(TestApiHarness::arr($incPub1Rels['tags'])['data']);
        self::assertSame([['type' => 'taxonomy--tag', 'id' => 'tag_pub']], $tagsRelData);

        self::assertCount(2, $incPub1Included);
        $includedById = [];
        foreach ($incPub1Included as $rawIncluded) {
            $incItem = TestApiHarness::arr($rawIncluded);
            $includedById[TestApiHarness::str($incItem['id'])] = $incItem;
        }
        self::assertArrayHasKey('auth_pub', $includedById);
        self::assertArrayHasKey('tag_pub', $includedById);

        $authAttrs = TestApiHarness::arr($includedById['auth_pub']['attributes']);
        self::assertSame('Alice Public', $authAttrs['display_name']);
        self::assertArrayNotHasKey('private_email', $authAttrs);
        self::assertArrayNotHasKey('created_by', $authAttrs);
        self::assertArrayNotHasKey('updated_by', $authAttrs);
        self::assertArrayNotHasKey('createdBy', $authAttrs);
        self::assertArrayNotHasKey('updatedBy', $authAttrs);

        // art_pub_2 references author: auth_draft (unpublished) -> omitted gracefully, 200 OK
        $incPub2 = $harness->request('GET', '/api/v1/content/content/article/art_pub_2?include=author');
        self::assertSame(200, $incPub2->getStatusCode());
        $incPub2Json = TestApiHarness::decodeJson($incPub2);
        self::assertArrayNotHasKey('included', $incPub2Json);
        self::assertArrayNotHasKey('relationships', TestApiHarness::arr($incPub2Json['data']));

        // 2g. All non-public endpoints & ?dry_run=true MUST return 401 when unauthenticated
        $unauthRequests = [
            ['GET', '/api/v1/content/content/article?dry_run=true', null],
            ['GET', '/api/v1/content/content/article/art_pub_1?dry_run=true', null],
            ['POST', '/api/v1/content/content/article', ['fields' => ['title' => 'Nope']]],
            ['PATCH', '/api/v1/content/content/article/art_pub_1', ['fields' => ['title' => 'Nope']]],
            ['DELETE', '/api/v1/content/content/article/art_pub_1', null],
            ['GET', '/api/v1/content/content/article/art_pub_1/revisions', null],
            ['POST', '/api/v1/content/content/article/art_pub_1/transitions', ['state' => 'archived']],
            ['GET', '/api/v1/config', null],
            ['GET', '/api/v1/config/api.cors', null],
            ['GET', '/api/v1/schema', null],
            ['GET', '/api/v1/schema/entities/content/article', null],
        ];

        foreach ($unauthRequests as [$method, $uri, $body]) {
            $res = $harness->request($method, $uri, body: $body);
            self::assertSame(401, $res->getStatusCode(), sprintf('Expected 401 for anonymous %s %s.', $method, $uri));
            self::assertSame('Bearer', $res->getHeaderLine('WWW-Authenticate'));
        }

        // 2h. Invalid, malformed, or revoked Bearer tokens on a PUBLIC bundle MUST return 401 (no silent downgrade!)
        $invalidTokenRes = $harness->request('GET', '/api/v1/content/content/article', token: 'invalid-token-xyz');
        self::assertSame(401, $invalidTokenRes->getStatusCode());

        $revokedTokenRes = $harness->request('GET', '/api/v1/content/content/article', token: $revokedIssued->plaintextToken);
        self::assertSame(401, $revokedTokenRes->getStatusCode());

        $malformedAuthRes = $harness->request('GET', '/api/v1/content/content/article', headers: [
            'Authorization' => 'Basic dXNlcjpwYXNz',
        ]);
        self::assertSame(401, $malformedAuthRes->getStatusCode());

        // 3. Authenticated request: Cache-Control: private, no-store, NO ETag, sees drafts & createdBy/updatedBy
        //    (and api_visible: false fields remain hidden consistently)
        $authList = $harness->request('GET', '/api/v1/content/content/article', token: $adminToken);
        self::assertSame(200, $authList->getStatusCode());
        self::assertSame('private, no-store', $authList->getHeaderLine('Cache-Control'));
        self::assertSame('Authorization, Accept', $authList->getHeaderLine('Vary'));
        self::assertSame('', $authList->getHeaderLine('ETag'));
        self::assertSame(5, TestApiHarness::arr(TestApiHarness::decodeJson($authList)['meta'])['total']);

        $authSingle = $harness->request('GET', '/api/v1/content/content/article/art_pub_1', token: $adminToken, headers: [
            'If-None-Match' => $singleEtag,
        ]);
        self::assertSame(200, $authSingle->getStatusCode());
        self::assertSame('private, no-store', $authSingle->getHeaderLine('Cache-Control'));
        self::assertSame('', $authSingle->getHeaderLine('ETag'));
        $authAttrsFull = TestApiHarness::arr(TestApiHarness::arr(TestApiHarness::decodeJson($authSingle)['data'])['attributes']);
        self::assertArrayHasKey('created_by', $authAttrsFull);
        self::assertArrayHasKey('updated_by', $authAttrsFull);
        self::assertArrayNotHasKey('createdBy', $authAttrsFull);
        self::assertArrayNotHasKey('updatedBy', $authAttrsFull);
        self::assertArrayNotHasKey('internal_notes', $authAttrsFull);

        // Authenticated caller can filter on created_by, but still cannot filter/sort on api_visible: false fields
        $authCreatedByFilter = $harness->request('GET', '/api/v1/content/content/article?filter[created_by]=system_seed', token: $adminToken);
        self::assertSame(200, $authCreatedByFilter->getStatusCode());

        $authHiddenFilter = $harness->request('GET', '/api/v1/content/content/article?filter[internal_notes][contains]=Confidential', token: $adminToken);
        self::assertSame(422, $authHiddenFilter->getStatusCode());

        $authHiddenSort = $harness->request('GET', '/api/v1/content/content/article?sort=internal_notes', token: $adminToken);
        self::assertSame(422, $authHiddenSort->getStatusCode());

        // Authenticated combined filter + sort with restricted field MUST still return 422
        $authCombinedRestrictedFilter = $harness->request(
            'GET',
            '/api/v1/content/content/article?filter[internal_notes][contains]=Confidential&sort=title',
            token: $adminToken,
        );
        self::assertSame(422, $authCombinedRestrictedFilter->getStatusCode());

        $authCombinedRestrictedSort = $harness->request(
            'GET',
            '/api/v1/content/content/article?filter[title]=Published&sort=internal_notes',
            token: $adminToken,
        );
        self::assertSame(422, $authCombinedRestrictedSort->getStatusCode());

        // Authenticated caller WITHOUT permission on bundle gets 403 (not 422) even when probing hidden field names
        $noPermToken = $harness->issueToken('no_perm', ['config.read']);
        $authForbiddenHiddenProbe = $harness->request('GET', '/api/v1/content/content/article?filter[internal_notes]=x', token: $noPermToken);
        self::assertSame(403, $authForbiddenHiddenProbe->getStatusCode());

        $authForbiddenList = $harness->request('GET', '/api/v1/content/internal/secret_bundle', token: $noPermToken);
        self::assertSame(403, $authForbiddenList->getStatusCode());

        $authForbiddenGet = $harness->request('GET', '/api/v1/content/internal/secret_bundle/sec_pub', token: $noPermToken);
        self::assertSame(403, $authForbiddenGet->getStatusCode());
    }

    private function seedSchemaAndContent(TestApiHarness $harness): void
    {
        $ctx = new ExecutionContext(TestApiHarness::systemActor(), 'seed-public-read');
        $ops = [
            // profile/author
            ['entity_type.create', ['id' => 'profile', 'label' => 'Profile']],
            ['bundle.create', ['entity_type' => 'profile', 'id' => 'author', 'label' => 'Author']],
            ['field_storage.create', ['entity_type' => 'profile', 'name' => 'display_name', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'profile', 'name' => 'private_email', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'profile', 'bundle' => 'author', 'field_name' => 'display_name', 'label' => 'Display Name', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'profile', 'bundle' => 'author', 'field_name' => 'private_email', 'label' => 'Private Email', 'api_visible' => false]],

            // taxonomy/tag
            ['entity_type.create', ['id' => 'taxonomy', 'label' => 'Taxonomy']],
            ['bundle.create', ['entity_type' => 'taxonomy', 'id' => 'tag', 'label' => 'Tag']],
            ['field_storage.create', ['entity_type' => 'taxonomy', 'name' => 'label', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'taxonomy', 'bundle' => 'tag', 'field_name' => 'label', 'label' => 'Label', 'required' => true]],

            // internal/secret_bundle (never public)
            ['entity_type.create', ['id' => 'internal', 'label' => 'Internal']],
            ['bundle.create', ['entity_type' => 'internal', 'id' => 'secret_bundle', 'label' => 'Secret']],
            ['field_storage.create', ['entity_type' => 'internal', 'name' => 'note', 'type' => 'string']],
            ['field_instance.attach', ['entity_type' => 'internal', 'bundle' => 'secret_bundle', 'field_name' => 'note', 'label' => 'Note', 'required' => true]],

            // content/article
            ['entity_type.create', ['id' => 'content', 'label' => 'Content']],
            ['bundle.create', ['entity_type' => 'content', 'id' => 'article', 'label' => 'Article']],
            ['field_storage.create', ['entity_type' => 'content', 'name' => 'title', 'type' => 'string']],
            ['field_storage.create', ['entity_type' => 'content', 'name' => 'internal_notes', 'type' => 'string']],
            ['field_storage.create', [
                'entity_type' => 'content',
                'name' => 'author',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'profile', 'target_bundles' => ['author']],
            ]],
            ['field_storage.create', [
                'entity_type' => 'content',
                'name' => 'private_ref',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'internal', 'target_bundles' => ['secret_bundle']],
            ]],
            ['field_storage.create', [
                'entity_type' => 'content',
                'name' => 'secret_ref',
                'type' => 'entity_reference',
                'settings' => ['target_entity_type' => 'profile', 'target_bundles' => ['author']],
            ]],
            ['field_storage.create', [
                'entity_type' => 'content',
                'name' => 'tags',
                'type' => 'entity_reference',
                'cardinality' => -1,
                'settings' => ['target_entity_type' => 'taxonomy', 'target_bundles' => ['tag']],
            ]],
            ['field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'title', 'label' => 'Title', 'required' => true]],
            ['field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'internal_notes', 'label' => 'Internal Notes', 'api_visible' => false]],
            ['field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'author', 'label' => 'Author']],
            ['field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'private_ref', 'label' => 'Private Ref']],
            ['field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'secret_ref', 'label' => 'Secret Ref', 'api_visible' => false]],
            ['field_instance.attach', ['entity_type' => 'content', 'bundle' => 'article', 'field_name' => 'tags', 'label' => 'Tags']],

            // Seed entities
            ['entity.create', [
                'entity_type' => 'profile',
                'bundle' => 'author',
                'id' => 'auth_pub',
                'state' => 'published',
                'fields' => ['display_name' => 'Alice Public', 'private_email' => 'alice@internal.example'],
            ]],
            ['entity.create', [
                'entity_type' => 'profile',
                'bundle' => 'author',
                'id' => 'auth_draft',
                'state' => 'draft',
                'fields' => ['display_name' => 'Bob Draft', 'private_email' => 'bob@internal.example'],
            ]],
            ['entity.create', [
                'entity_type' => 'taxonomy',
                'bundle' => 'tag',
                'id' => 'tag_pub',
                'state' => 'published',
                'fields' => ['label' => 'Public Tag'],
            ]],
            ['entity.create', [
                'entity_type' => 'taxonomy',
                'bundle' => 'tag',
                'id' => 'tag_draft',
                'state' => 'draft',
                'fields' => ['label' => 'Draft Tag'],
            ]],
            ['entity.create', [
                'entity_type' => 'internal',
                'bundle' => 'secret_bundle',
                'id' => 'sec_pub',
                'state' => 'published',
                'fields' => ['note' => 'Top secret'],
            ]],
            ['entity.create', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'id' => 'art_pub_1',
                'state' => 'published',
                'fields' => [
                    'title' => 'Published One',
                    'internal_notes' => 'Confidential editorial note',
                    'author' => 'auth_pub',
                    'private_ref' => 'sec_pub',
                    'secret_ref' => 'auth_pub',
                    'tags' => ['tag_pub', 'tag_draft'],
                ],
            ]],
            ['entity.create', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'id' => 'art_pub_2',
                'state' => 'published',
                'fields' => [
                    'title' => 'Published Two',
                    'internal_notes' => 'Second secret',
                    'author' => 'auth_draft',
                ],
            ]],
            ['entity.create', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'id' => 'art_draft',
                'state' => 'draft',
                'fields' => ['title' => 'Draft Secret'],
            ]],
            ['entity.create', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'id' => 'art_in_review',
                'state' => 'in_review',
                'fields' => ['title' => 'Review Secret'],
            ]],
            ['entity.create', [
                'entity_type' => 'content',
                'bundle' => 'article',
                'id' => 'art_archived',
                'state' => 'archived',
                'fields' => ['title' => 'Archived Secret'],
            ]],
        ];

        foreach ($ops as [$operation, $input]) {
            $harness->operationBus->execute(new OperationRequest($operation, $input, $ctx));
        }
    }

    public function testAnonymousAnyOfFilteringEnforcesPublishedOnlyVisibilityAndPrivateBundleIsolation(): void
    {
        $harness = new TestApiHarness();
        $this->seedSchemaAndContent($harness);

        $roles = $harness->kernel->container()->get(RoleRepositoryInterface::class);
        self::assertInstanceOf(RoleRepositoryInterface::class, $roles);

        $roles->save(new Role(
            id: AuthenticatedActor::ANONYMOUS_ROLE_ID,
            name: AuthenticatedActor::ANONYMOUS_ROLE_NAME,
            label: 'Anonymous',
            permissions: ['entity.content.article.read_published'],
        ));

        // 1. Anonymous any_of search matching both published and draft/in_review/archived titles returns ONLY published items
        $pubSearch = $harness->request(
            'GET',
            '/api/v1/content/content/article?filter[any_of][0][title][contains]=Secret&filter[any_of][1][title][contains]=Published+Two',
        );
        self::assertSame(200, $pubSearch->getStatusCode());
        self::assertSame('public, max-age=60', $pubSearch->getHeaderLine('Cache-Control'));
        $pubJson = TestApiHarness::decodeJson($pubSearch);
        self::assertSame(1, TestApiHarness::arr($pubJson['meta'])['total']);
        self::assertSame(['art_pub_2'], array_column(TestApiHarness::arr($pubJson['data']), 'id'));

        // 2. Combined top-level filter[state]=published + filter[any_of] succeeds for anonymous read_published
        $combinedPub = $harness->request(
            'GET',
            '/api/v1/content/content/article?filter[state]=published&filter[any_of][0][title][contains]=One&filter[any_of][1][title][contains]=Two&sort=title',
        );
        self::assertSame(200, $combinedPub->getStatusCode());
        $combinedJson = TestApiHarness::decodeJson($combinedPub);
        self::assertSame(2, TestApiHarness::arr($combinedJson['meta'])['total']);
        self::assertSame(['art_pub_1', 'art_pub_2'], array_column(TestApiHarness::arr($combinedJson['data']), 'id'));

        // 3. Anonymous any_of attempting non-published state filter in any branch -> 401 Unauthorized
        foreach (['draft', 'in_review', 'archived'] as $forbiddenState) {
            $stateProbe = $harness->request(
                'GET',
                '/api/v1/content/content/article?filter[any_of][0][title]=Published+One&filter[any_of][1][state]=' . $forbiddenState,
            );
            self::assertSame(401, $stateProbe->getStatusCode(), $forbiddenState);
            self::assertSame('Bearer', $stateProbe->getHeaderLine('WWW-Authenticate'), $forbiddenState);
        }

        // 4. Anonymous any_of referencing api_visible: false or redacted actor columns -> 422 Problem Details
        foreach ([
            '/api/v1/content/content/article?filter[any_of][0][internal_notes][contains]=Confidential' => 'filter.any_of.0.internal_notes',
            '/api/v1/content/content/article?filter[any_of][0][title]=Published+One&filter[any_of][1][secret_ref]=auth_pub' => 'filter.any_of.1.secret_ref',
            '/api/v1/content/content/article?filter[any_of][0][createdBy]=system_seed' => 'filter.any_of.0.createdBy',
            '/api/v1/content/content/article?filter[any_of][0][created_by]=system_seed' => 'filter.any_of.0.created_by',
            '/api/v1/content/content/article?filter[any_of][0][updatedBy]=system_seed' => 'filter.any_of.0.updatedBy',
            '/api/v1/content/content/article?filter[any_of][0][updated_by]=system_seed' => 'filter.any_of.0.updated_by',
        ] as $uri => $expectedPath) {
            $res = $harness->request('GET', $uri);
            self::assertSame(422, $res->getStatusCode(), $uri);
            self::assertSame('application/problem+json', $res->getHeaderLine('Content-Type'), $uri);
            $errors = TestApiHarness::arr(TestApiHarness::decodeJson($res)['errors']);
            self::assertSame($expectedPath, TestApiHarness::arr($errors[0])['path'], $uri);
        }

        // 5. Private bundle probe via any_of still returns 401 (never leaks hidden field names via 422)
        $privateProbe = $harness->request(
            'GET',
            '/api/v1/content/internal/secret_bundle?filter[any_of][0][created_by]=system_seed',
        );
        self::assertSame(401, $privateProbe->getStatusCode());
        self::assertSame('Bearer', $privateProbe->getHeaderLine('WWW-Authenticate'));
    }
}
