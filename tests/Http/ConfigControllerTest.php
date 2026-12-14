<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PhrameCms\Config\ConfigManager;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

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
        self::assertTrue($dryPutMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryPutMeta);
        self::assertTrue($dryPutMeta['changed']);
        self::assertNull($dryPutMeta['snapshot_id']);
        self::assertArrayNotHasKey('snapshotId', $dryPutMeta);

        // Confirm config still does not exist
        self::assertSame(404, $harness->request('GET', '/api/v1/config/site.settings', $readerToken)->getStatusCode());

        // 3. Live PUT (flat wrapper) -> 200 with snapshot_id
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
        self::assertFalse($livePutMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $livePutMeta);
        self::assertTrue($livePutMeta['changed']);
        $snapshotId = TestApiHarness::str($livePutMeta['snapshot_id']);
        self::assertArrayNotHasKey('snapshotId', $livePutMeta);

        // Second PUT with another config
        self::assertSame(200, $harness->request(
            'PUT',
            '/api/v1/config/site.theme',
            $writerToken,
            ['primary' => 'indigo'],
        )->getStatusCode());

        // 4. GET list with ?prefix= and GET single
        $listAllRes = $harness->request('GET', '/api/v1/config?prefix=site.', $readerToken);
        self::assertSame(200, $listAllRes->getStatusCode());
        $listAll = TestApiHarness::decodeJson($listAllRes);
        self::assertSame(2, TestApiHarness::arr($listAll['meta'])['count']);
        self::assertSame(['site.settings', 'site.theme'], array_column(TestApiHarness::arr($listAll['data']), 'id'));

        $getSettingsRes = $harness->request('GET', '/api/v1/config/site.settings', $readerToken);
        self::assertSame(200, $getSettingsRes->getStatusCode());
        $getSettings = TestApiHarness::arr(TestApiHarness::decodeJson($getSettingsRes)['data']);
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

        $diffMatchingPrefix = $harness->request('GET', '/api/v1/config/diff?snapshot_id=' . $snapshotId . '&prefix=site.settings', $readerToken);
        self::assertSame(200, $diffMatchingPrefix->getStatusCode());
        self::assertFalse(TestApiHarness::arr(TestApiHarness::decodeJson($diffMatchingPrefix)['meta'])['empty']);

        $diffOtherPrefix = $harness->request('GET', '/api/v1/config/diff?snapshot_id=' . $snapshotId . '&prefix=other.', $readerToken);
        self::assertSame(200, $diffOtherPrefix->getStatusCode());
        self::assertTrue(TestApiHarness::arr(TestApiHarness::decodeJson($diffOtherPrefix)['meta'])['empty']);

        $missingSnapshot = $harness->request('GET', '/api/v1/config/diff?snapshot_id=snap_missing', $readerToken);
        self::assertSame(404, $missingSnapshot->getStatusCode());

        // ?directory= and other unrecognized params are rejected with 422 Problem Details
        $directoryDiff = $harness->request('GET', '/api/v1/config/diff?directory=/etc', $readerToken);
        self::assertSame(422, $directoryDiff->getStatusCode());
        self::assertSame('application/problem+json', $directoryDiff->getHeaderLine('Content-Type'));
        $directoryErrors = TestApiHarness::arr(TestApiHarness::decodeJson($directoryDiff)['errors']);
        self::assertSame('directory', TestApiHarness::arr($directoryErrors[0])['path']);
        self::assertSame('additionalProperties', TestApiHarness::arr($directoryErrors[0])['keyword']);

        $pharDiff = $harness->request('GET', '/api/v1/config/diff?directory=phar:///tmp/test.phar', $readerToken);
        self::assertSame(422, $pharDiff->getStatusCode());

        $conflictingDiff = $harness->request('GET', '/api/v1/config/diff?snapshot_id=a&directory=/tmp/x', $readerToken);
        self::assertSame(422, $conflictingDiff->getStatusCode());

        $badDiffPrefix = $harness->request('GET', '/api/v1/config/diff?prefix[]=bad', $readerToken);
        self::assertSame(422, $badDiffPrefix->getStatusCode());
        $badDiffPrefixErrors = TestApiHarness::arr(TestApiHarness::decodeJson($badDiffPrefix)['errors']);
        self::assertSame('prefix', TestApiHarness::arr($badDiffPrefixErrors[0])['path']);
        self::assertSame('type', TestApiHarness::arr($badDiffPrefixErrors[0])['keyword']);

        // 6. Dry-run DELETE -> 200 zero delete; Live DELETE -> 200; Missing DELETE -> 404
        $dryDelete = $harness->request(
            'DELETE',
            '/api/v1/config/site.theme?dry_run=true',
            $writerToken,
            ['reason' => 'Dry delete'],
        );
        self::assertSame(200, $dryDelete->getStatusCode());
        $dryDeleteMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryDelete)['meta']);
        self::assertTrue($dryDeleteMeta['dry_run']);
        self::assertArrayNotHasKey('dryRun', $dryDeleteMeta);
        self::assertFalse($dryDeleteMeta['deleted']);
        self::assertNull($dryDeleteMeta['snapshot_id']);
        self::assertArrayNotHasKey('snapshotId', $dryDeleteMeta);
        self::assertSame(200, $harness->request('GET', '/api/v1/config/site.theme', $readerToken)->getStatusCode());

        $dryDeleteWithReasonQuery = $harness->request(
            'DELETE',
            '/api/v1/config/site.theme?dry_run=true&reason=Dry+query+delete',
            $writerToken,
        );
        self::assertSame(200, $dryDeleteWithReasonQuery->getStatusCode());
        $dryDeleteQueryMeta = TestApiHarness::arr(TestApiHarness::decodeJson($dryDeleteWithReasonQuery)['meta']);
        self::assertTrue($dryDeleteQueryMeta['dry_run']);
        self::assertFalse($dryDeleteQueryMeta['deleted']);
        self::assertSame(200, $harness->request('GET', '/api/v1/config/site.theme', $readerToken)->getStatusCode());

        $liveDelete = $harness->request(
            'DELETE',
            '/api/v1/config/site.theme?reason=Cleanup',
            $writerToken,
        );
        self::assertSame(200, $liveDelete->getStatusCode());
        $liveDeleteMeta = TestApiHarness::arr(TestApiHarness::decodeJson($liveDelete)['meta']);
        self::assertFalse($liveDeleteMeta['dry_run']);
        self::assertTrue($liveDeleteMeta['deleted']);
        $deleteSnapshotId = TestApiHarness::str($liveDeleteMeta['snapshot_id']);
        self::assertArrayNotHasKey('snapshotId', $liveDeleteMeta);
        $configManager = $harness->kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);
        $deleteSnapshot = $configManager->getSnapshot($deleteSnapshotId);
        self::assertNotNull($deleteSnapshot);
        self::assertSame('Cleanup', $deleteSnapshot->reason);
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

        // Non-string prefix query param -> 422 with path/keyword assertions
        $badPrefix = $harness->request('GET', '/api/v1/config?prefix[]=bad', $readerToken);
        self::assertSame(422, $badPrefix->getStatusCode());
        self::assertSame('application/problem+json', $badPrefix->getHeaderLine('Content-Type'));
        $badPrefixErrors = TestApiHarness::arr(TestApiHarness::decodeJson($badPrefix)['errors']);
        self::assertCount(1, $badPrefixErrors);
        self::assertSame('prefix', TestApiHarness::arr($badPrefixErrors[0])['path']);
        self::assertSame('type', TestApiHarness::arr($badPrefixErrors[0])['keyword']);
        self::assertSame('Query parameter "prefix" must be a string.', TestApiHarness::arr($badPrefixErrors[0])['message']);

        // Unrecognized query parameter on config list -> 422 Problem Details (additionalProperties)
        $unknownListParam = $harness->request('GET', '/api/v1/config?unknown=1', $readerToken);
        self::assertSame(422, $unknownListParam->getStatusCode());
        self::assertSame('application/problem+json', $unknownListParam->getHeaderLine('Content-Type'));
        $unknownListErrors = TestApiHarness::arr(TestApiHarness::decodeJson($unknownListParam)['errors']);
        self::assertCount(1, $unknownListErrors);
        self::assertSame('unknown', TestApiHarness::arr($unknownListErrors[0])['path']);
        self::assertSame('additionalProperties', TestApiHarness::arr($unknownListErrors[0])['keyword']);
        self::assertSame('Unknown query parameter "unknown". Allowed parameters: prefix.', TestApiHarness::arr($unknownListErrors[0])['message']);

        // Combined unrecognized + non-string query params on config list collects all validation errors
        $combinedBadList = $harness->request('GET', '/api/v1/config?unknown=1&prefix[]=bad', $readerToken);
        self::assertSame(422, $combinedBadList->getStatusCode());
        $combinedBadListErrors = TestApiHarness::arr(TestApiHarness::decodeJson($combinedBadList)['errors']);
        self::assertCount(2, $combinedBadListErrors);
        self::assertSame('unknown', TestApiHarness::arr($combinedBadListErrors[0])['path']);
        self::assertSame('additionalProperties', TestApiHarness::arr($combinedBadListErrors[0])['keyword']);
        self::assertSame('prefix', TestApiHarness::arr($combinedBadListErrors[1])['path']);
        self::assertSame('type', TestApiHarness::arr($combinedBadListErrors[1])['keyword']);

        // Unrecognized query param on config DELETE -> 422 Problem Details (while ?reason=... remains valid)
        $badDeleteQuery = $harness->request('DELETE', '/api/v1/config/site.settings?foo=bar', $writerToken);
        self::assertSame(422, $badDeleteQuery->getStatusCode());
        self::assertSame('application/problem+json', $badDeleteQuery->getHeaderLine('Content-Type'));

        // Non-string ?reason[]=bad on DELETE -> 422
        $badDeleteReasonQuery = $harness->request('DELETE', '/api/v1/config/site.settings?reason[]=bad', $writerToken);
        self::assertSame(422, $badDeleteReasonQuery->getStatusCode());
        $badDeleteReasonErrors = TestApiHarness::arr(TestApiHarness::decodeJson($badDeleteReasonQuery)['errors']);
        self::assertSame('reason', TestApiHarness::arr($badDeleteReasonErrors[0])['path']);

        // Malformed PUT payloads: non-object data, wrong data.type, non-string reason/meta.reason -> 422
        $badPutCases = [
            ['payload' => ['data' => 'not-an-object'], 'path' => 'data'],
            ['payload' => ['data' => ['a', 'b']], 'path' => 'data'],
            ['payload' => ['data' => ['type' => 'other', 'attributes' => ['k' => 'v']]], 'path' => 'data.type'],
            ['payload' => ['data' => ['k' => 'v'], 'reason' => 123], 'path' => 'reason'],
            ['payload' => ['data' => ['k' => 'v'], 'meta' => ['reason' => ['bad']]], 'path' => 'meta.reason'],
        ];
        foreach ($badPutCases as $case) {
            $res = $harness->request('PUT', '/api/v1/config/site.settings', $writerToken, $case['payload']);
            self::assertSame(422, $res->getStatusCode(), json_encode($case['payload'], JSON_THROW_ON_ERROR));
            $errors = TestApiHarness::arr(TestApiHarness::decodeJson($res)['errors']);
            self::assertSame($case['path'], TestApiHarness::arr($errors[0])['path']);
        }
    }

    public function testPutRejectsMalformedJsonApiEnvelopesWithoutPersisting(): void
    {
        $harness = new TestApiHarness();
        $readerToken = $harness->issueToken('cfg_reader', ['config.read']);
        $writerToken = $harness->issueToken('cfg_writer', ['config.read', 'config.write']);

        $malformedPayloads = [
            'string attributes with config type' => [
                'data' => [
                    'type' => 'config',
                    'attributes' => 'invalid',
                ],
            ],
            'int attributes with config type and id' => [
                'data' => [
                    'type' => 'config',
                    'id' => 'site.settings',
                    'attributes' => 123,
                ],
            ],
            'list attributes only' => [
                'data' => [
                    'attributes' => ['a', 'b'],
                ],
            ],
            'null attributes only' => [
                'data' => [
                    'attributes' => null,
                ],
            ],
        ];

        foreach ($malformedPayloads as $label => $payload) {
            $response = $harness->request('PUT', '/api/v1/config/site.settings', $writerToken, $payload);
            self::assertSame(422, $response->getStatusCode(), $label);
            self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'), $label);
            $errors = TestApiHarness::arr(TestApiHarness::decodeJson($response)['errors']);
            self::assertSame('data.attributes', TestApiHarness::arr($errors[0])['path'], $label);
            self::assertSame('type', TestApiHarness::arr($errors[0])['keyword'], $label);
        }

        // Confirm nothing was persisted to active storage
        self::assertSame(404, $harness->request('GET', '/api/v1/config/site.settings', $readerToken)->getStatusCode());

        // Legitimate flat config map that happens to include an "attributes" key alongside other keys remains valid
        $flatPut = $harness->request('PUT', '/api/v1/config/site.flat', $writerToken, [
            'data' => [
                'attributes' => 'custom-value',
                'enabled' => true,
            ],
        ]);
        self::assertSame(200, $flatPut->getStatusCode());
        $storedFlat = TestApiHarness::arr(
            TestApiHarness::decodeJson($harness->request('GET', '/api/v1/config/site.flat', $readerToken))['data'],
        );
        self::assertSame(['attributes' => 'custom-value', 'enabled' => true], $storedFlat['attributes']);
    }

    public function testDeleteExtractsReasonFromNonSeekableBodyStream(): void
    {
        $harness = new TestApiHarness();
        $writerToken = $harness->issueToken('cfg_writer', ['config.read', 'config.write']);

        self::assertSame(200, $harness->request(
            'PUT',
            '/api/v1/config/site.stream',
            $writerToken,
            ['enabled' => true],
        )->getStatusCode());

        $stream = new class ('{"reason":"Non-seekable delete reason"}') implements StreamInterface {
            private bool $consumed = false;

            public function __construct(private readonly string $contents) {}

            public function __toString(): string
            {
                return $this->getContents();
            }

            public function close(): void {}

            public function detach()
            {
                return null;
            }

            public function getSize(): int
            {
                return strlen($this->contents);
            }

            public function tell(): int
            {
                return $this->consumed ? strlen($this->contents) : 0;
            }

            public function eof(): bool
            {
                return $this->consumed;
            }

            public function isSeekable(): bool
            {
                return false;
            }

            public function seek(int $offset, int $whence = SEEK_SET): void
            {
                throw new RuntimeException('Stream is not seekable.');
            }

            public function rewind(): void
            {
                throw new RuntimeException('Stream is not seekable.');
            }

            public function isWritable(): bool
            {
                return false;
            }

            public function write(string $string): int
            {
                throw new RuntimeException('Stream is not writable.');
            }

            public function isReadable(): bool
            {
                return true;
            }

            public function read(int $length): string
            {
                return $this->getContents();
            }

            public function getContents(): string
            {
                if ($this->consumed) {
                    return '';
                }

                $this->consumed = true;

                return $this->contents;
            }

            public function getMetadata(?string $key = null): mixed
            {
                return $key === null ? [] : null;
            }
        };

        $request = $harness->psr17
            ->createServerRequest('DELETE', '/api/v1/config/site.stream')
            ->withHeader('Authorization', 'Bearer ' . $writerToken)
            ->withHeader('Content-Type', 'application/vnd.api+json')
            ->withBody($stream);

        $response = $harness->httpKernel->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $meta = TestApiHarness::arr(TestApiHarness::decodeJson($response)['meta']);
        self::assertTrue($meta['deleted']);
        $snapshotId = TestApiHarness::str($meta['snapshot_id']);

        $configManager = $harness->kernel->container()->get(ConfigManager::class);
        self::assertInstanceOf(ConfigManager::class, $configManager);
        $snapshot = $configManager->getSnapshot($snapshotId);
        self::assertNotNull($snapshot);
        self::assertSame('Non-seekable delete reason', $snapshot->reason);
    }
}
