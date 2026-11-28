<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PHPUnit\Framework\TestCase;

final class ConfigControllerTest extends TestCase
{
    public function testConfigListGetPutDeleteDryRunAndDiff(): void
    {
        $harness = new TestApiHarness();
        $readerToken = $harness->issueToken('cfg_reader', ['config.read']);
        $writerToken = $harness->issueToken('cfg_writer', ['config.read', 'config.write']);

        // 1. Missing config -> 404 Problem Details
        $missingGet = $harness->request('GET', '/api/v1/config/site.settings', $readerToken);
        self::assertSame(404, $missingGet->getStatusCode());
        self::assertSame('application/problem+json', $missingGet->getHeaderLine('Content-Type'));

        // 2. Dry-run PUT -> 200 diff preview with zero write
        $dryPut = $harness->request(
            'PUT',
            '/api/v1/config/site.settings?dry_run=true',
            $writerToken,
            [
                'data' => [
                    'type' => 'config',
                    'id' => 'site.settings',
                    'attributes' => ['name' => 'PhrameCMS', 'locale' => 'en'],
                ],
                'meta' => ['reason' => 'Dry run check'],
            ],
        );
        self::assertSame(200, $dryPut->getStatusCode());
        self::assertSame('application/vnd.api+json', $dryPut->getHeaderLine('Content-Type'));
        $dryPutMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryPut)['meta']);
        self::assertTrue($dryPutMeta['dryRun']);
        self::assertTrue($dryPutMeta['changed']);
        self::assertNull($dryPutMeta['snapshotId']);

        // Confirm config still does not exist
        self::assertSame(404, $harness->request('GET', '/api/v1/config/site.settings', $readerToken)->getStatusCode());

        // 3. Live PUT (flat wrapper) -> 200 with snapshotId
        $livePut = $harness->request(
            'PUT',
            '/api/v1/config/site.settings',
            $writerToken,
            [
                'data' => ['name' => 'PhrameCMS', 'locale' => 'en'],
                'reason' => 'Initial site settings',
            ],
        );
        self::assertSame(200, $livePut->getStatusCode());
        $livePutMeta = TestApiHarness::arr(TestApiHarness::decodeJson($livePut)['meta']);
        self::assertFalse($livePutMeta['dryRun']);
        self::assertTrue($livePutMeta['changed']);
        $snapshotId = TestApiHarness::str($livePutMeta['snapshotId']);

        // Second PUT with another config
        self::assertSame(200, $harness->request(
            'PUT',
            '/api/v1/config/site.theme',
            $writerToken,
            ['primary' => 'indigo'],
        )->getStatusCode());

        // 4. GET list with ?prefix= and GET single
        $listAll = TestApiHarness::decodeJson($harness->request('GET', '/api/v1/config?prefix=site.', $readerToken));
        self::assertSame(2, TestApiHarness::arr($listAll['meta'])['count']);
        self::assertSame(['site.settings', 'site.theme'], array_column(TestApiHarness::arr($listAll['data']), 'id'));

        $getSettings = TestApiHarness::arr(TestApiHarness::decodeJson($harness->request('GET', '/api/v1/config/site.settings', $readerToken))['data']);
        self::assertSame('config', $getSettings['type']);
        self::assertSame('site.settings', $getSettings['id']);
        self::assertSame(['locale' => 'en', 'name' => 'PhrameCMS'], $getSettings['attributes']);
        self::assertIsString(TestApiHarness::arr($getSettings['meta'])['hash']);

        // 5. GET /api/v1/config/diff against snapshot_id (and 404 on missing snapshot, 422 on conflicting sources)
        self::assertSame(200, $harness->request(
            'PUT',
            '/api/v1/config/site.settings',
            $writerToken,
            ['data' => ['name' => 'PhrameCMS v2', 'locale' => 'en']],
        )->getStatusCode());

        $diffRes = $harness->request('GET', '/api/v1/config/diff?snapshot_id=' . $snapshotId, $readerToken);
        self::assertSame(200, $diffRes->getStatusCode());
        $diffMeta = TestApiHarness::arr(TestApiHarness::decodeJson($diffRes)['meta']);
        self::assertFalse($diffMeta['empty']);

        $missingSnapshot = $harness->request('GET', '/api/v1/config/diff?snapshot_id=snap_missing', $readerToken);
        self::assertSame(404, $missingSnapshot->getStatusCode());

        $conflictingDiff = $harness->request('GET', '/api/v1/config/diff?snapshot_id=a&directory=/tmp/x', $readerToken);
        self::assertSame(422, $conflictingDiff->getStatusCode());

        // 6. Dry-run DELETE -> 200 zero delete; Live DELETE -> 200; Missing DELETE -> 404
        $dryDelete = $harness->request(
            'DELETE',
            '/api/v1/config/site.theme?dry_run=true',
            $writerToken,
            ['reason' => 'Dry delete'],
        );
        self::assertSame(200, $dryDelete->getStatusCode());
        $dryDeleteMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryDelete)['meta']);
        self::assertTrue($dryDeleteMeta['dryRun']);
        self::assertFalse($dryDeleteMeta['deleted']);
        self::assertSame(200, $harness->request('GET', '/api/v1/config/site.theme', $readerToken)->getStatusCode());

        $dryDeleteWithReasonQuery = $harness->request(
            'DELETE',
            '/api/v1/config/site.theme?dry_run=true&reason=Dry+query+delete',
            $writerToken,
        );
        self::assertSame(200, $dryDeleteWithReasonQuery->getStatusCode());
        $dryDeleteQueryMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryDeleteWithReasonQuery)['meta']);
        self::assertTrue($dryDeleteQueryMeta['dryRun']);
        self::assertFalse($dryDeleteQueryMeta['deleted']);
        self::assertSame(200, $harness->request('GET', '/api/v1/config/site.theme', $readerToken)->getStatusCode());

        $liveDelete = $harness->request(
            'DELETE',
            '/api/v1/config/site.theme?reason=Cleanup',
            $writerToken,
        );
        self::assertSame(200, $liveDelete->getStatusCode());
        self::assertTrue(TestApiHarness::arr(TestApiHarness::decodeJson($liveDelete)['meta'])['deleted']);
        self::assertSame(404, $harness->request('GET', '/api/v1/config/site.theme', $readerToken)->getStatusCode());

        $missingDelete = $harness->request('DELETE', '/api/v1/config/site.theme', $writerToken);
        self::assertSame(404, $missingDelete->getStatusCode());
    }

    public function testConfigAuthorizationAndValidationErrors(): void
    {
        $harness = new TestApiHarness();
        $readerToken = $harness->issueToken('cfg_reader', ['config.read']);
        $writerToken = $harness->issueToken('cfg_writer', ['config.read', 'config.write']);

        // Unauthorized PUT -> 403 Problem Details
        $forbiddenPut = $harness->request('PUT', '/api/v1/config/site.settings', $readerToken, ['name' => 'No']);
        self::assertSame(403, $forbiddenPut->getStatusCode());
        self::assertSame('application/problem+json', $forbiddenPut->getHeaderLine('Content-Type'));

        // Invalid config name -> 422 Problem Details
        $invalidName = $harness->request('GET', '/api/v1/config/INVALID_NAME', $readerToken);
        self::assertSame(422, $invalidName->getStatusCode());

        // Invalid JSON body -> 422 Problem Details
        $invalidJson = $harness->request('PUT', '/api/v1/config/site.settings', $writerToken, '{bad-json');
        self::assertSame(422, $invalidJson->getStatusCode());

        // JSON:API resource ID mismatch -> 422
        $mismatchId = $harness->request('PUT', '/api/v1/config/site.settings', $writerToken, [
            'data' => [
                'type' => 'config',
                'id' => 'other.settings',
                'attributes' => ['name' => 'Bad'],
            ],
        ]);
        self::assertSame(422, $mismatchId->getStatusCode());

        // Non-string prefix query param -> 422
        $badPrefix = $harness->request('GET', '/api/v1/config?prefix[]=bad', $readerToken);
        self::assertSame(422, $badPrefix->getStatusCode());

        // Unrecognized query param on config DELETE -> 422 Problem Details (while ?reason=... remains valid)
        $badDeleteQuery = $harness->request('DELETE', '/api/v1/config/site.settings?foo=bar', $writerToken);
        self::assertSame(422, $badDeleteQuery->getStatusCode());
        self::assertSame('application/problem+json', $badDeleteQuery->getHeaderLine('Content-Type'));
    }
}
