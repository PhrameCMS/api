<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PhrameCms\Api\Http\Support\EntityHydrator;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EntityHydratorTest extends TestCase
{
    public function testHydrateRecordPreservesDisplayLabelWhenPresent(): void
    {
        $record = EntityHydrator::hydrateRecord([
            'id' => 'person_ada',
            'entityType' => 'profile',
            'bundle' => 'person',
            'revisionId' => 'rev_1',
            'state' => 'published',
            'displayLabel' => 'Ada Lovelace',
            'fields' => [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
            ],
            'createdAt' => '2026-11-25T10:00:00+00:00',
            'updatedAt' => '2026-11-25T10:05:00+00:00',
            'createdBy' => 'usr_1',
            'updatedBy' => 'usr_2',
        ]);

        self::assertSame('Ada Lovelace', $record->displayLabel);
        self::assertSame('Ada Lovelace', $record->displayLabel());
    }

    public function testHydrateRecordFallsBackToNullWhenDisplayLabelOmittedOrNull(): void
    {
        $basePayload = [
            'id' => 'art_1',
            'entityType' => 'node',
            'bundle' => 'article',
            'revisionId' => 'rev_1',
            'state' => 'draft',
            'fields' => [
                'title' => 'Fallback Title',
                'slug' => 'fallback-title',
            ],
            'createdAt' => '2026-11-25T10:00:00+00:00',
            'updatedAt' => '2026-11-25T10:05:00+00:00',
            'createdBy' => 'usr_1',
            'updatedBy' => 'usr_2',
        ];

        $omitted = EntityHydrator::hydrateRecord($basePayload);
        self::assertNull($omitted->displayLabel);
        self::assertSame('Fallback Title', $omitted->displayLabel());

        $explicitNull = EntityHydrator::hydrateRecord(array_merge($basePayload, ['displayLabel' => null]));
        self::assertNull($explicitNull->displayLabel);
        self::assertSame('Fallback Title', $explicitNull->displayLabel());
    }

    public function testHydrateRecordRejectsNonStringDisplayLabel(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('displayLabel');

        EntityHydrator::hydrateRecord([
            'id' => 'art_1',
            'entityType' => 'node',
            'bundle' => 'article',
            'revisionId' => 'rev_1',
            'state' => 'draft',
            'displayLabel' => 12345,
            'fields' => ['title' => 'Test'],
            'createdAt' => '2026-11-25T10:00:00+00:00',
            'updatedAt' => '2026-11-25T10:05:00+00:00',
            'createdBy' => 'usr_1',
            'updatedBy' => 'usr_2',
        ]);
    }

    public function testHydratePagePreservesItemDisplayLabels(): void
    {
        $page = EntityHydrator::hydratePage([
            'items' => [
                [
                    'id' => 'person_1',
                    'entityType' => 'profile',
                    'bundle' => 'person',
                    'revisionId' => 'rev_1',
                    'state' => 'published',
                    'displayLabel' => 'Grace Hopper',
                    'fields' => ['first_name' => 'Grace', 'last_name' => 'Hopper'],
                    'createdAt' => '2026-11-25T10:00:00+00:00',
                    'updatedAt' => '2026-11-25T10:05:00+00:00',
                    'createdBy' => 'usr_1',
                    'updatedBy' => 'usr_1',
                ],
                [
                    'id' => 'person_2',
                    'entityType' => 'profile',
                    'bundle' => 'person',
                    'revisionId' => 'rev_2',
                    'state' => 'draft',
                    'fields' => ['first_name' => 'Alan'],
                    'createdAt' => '2026-11-25T10:00:00+00:00',
                    'updatedAt' => '2026-11-25T10:05:00+00:00',
                    'createdBy' => 'usr_1',
                    'updatedBy' => 'usr_1',
                ],
            ],
            'total' => 2,
            'limit' => 20,
            'offset' => 0,
        ]);

        self::assertCount(2, $page->items);
        self::assertSame('Grace Hopper', $page->items[0]->displayLabel);
        self::assertSame('Grace Hopper', $page->items[0]->displayLabel());
        self::assertNull($page->items[1]->displayLabel);
        self::assertSame('person_2', $page->items[1]->displayLabel());
    }

    public function testRequireRecordArrayReturnsTypedRecordOrThrows(): void
    {
        $record = EntityHydrator::requireRecordArray(['entity' => ['id' => 'art_1', 0 => 'val']], 'entity');
        self::assertSame(['id' => 'art_1', '0' => 'val'], $record);

        try {
            EntityHydrator::requireRecordArray([], 'entity');
            self::fail('Expected EntityNotFoundException for missing key.');
        } catch (EntityNotFoundException $e) {
            self::assertSame('Entity payload missing from operation result.', $e->getMessage());
        }

        $this->expectException(EntityNotFoundException::class);
        $this->expectExceptionMessage('Entity payload missing from operation result.');
        EntityHydrator::requireRecordArray(['entity' => 'not-an-array'], 'entity');
    }

    public function testHydratePageRejectsNonIntegerTotalLimitAndOffsetIndividually(): void
    {
        foreach ([
            'non-int total' => ['items' => [], 'total' => '0', 'limit' => 10, 'offset' => 0],
            'non-int limit' => ['items' => [], 'total' => 0, 'limit' => '10', 'offset' => 0],
            'non-int offset' => ['items' => [], 'total' => 0, 'limit' => 10, 'offset' => '0'],
            'missing limit' => ['items' => [], 'total' => 0, 'offset' => 0],
            'missing offset' => ['items' => [], 'total' => 0, 'limit' => 10],
        ] as $label => $payload) {
            try {
                EntityHydrator::hydratePage($payload);
                self::fail(sprintf('Expected RuntimeException for %s.', $label));
            } catch (RuntimeException $e) {
                self::assertSame('Serialized entity page pagination fields must be integers.', $e->getMessage(), $label);
            }
        }
    }
}
