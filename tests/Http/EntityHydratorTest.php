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
            'entity_type' => 'profile',
            'bundle' => 'person',
            'revision_id' => 'rev_1',
            'state' => 'published',
            'display_label' => 'Ada Lovelace',
            'fields' => [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
            ],
            'created_at' => '2026-11-25T10:00:00+00:00',
            'updated_at' => '2026-11-25T10:05:00+00:00',
            'created_by' => 'usr_1',
            'updated_by' => 'usr_2',
        ]);

        self::assertSame('person_ada', $record->id);
        self::assertSame('profile', $record->entityType);
        self::assertSame('person', $record->bundle);
        self::assertSame('rev_1', $record->revisionId);
        self::assertSame('usr_1', $record->createdBy);
        self::assertSame('usr_2', $record->updatedBy);
        self::assertSame('Ada Lovelace', $record->displayLabel);
        self::assertSame('Ada Lovelace', $record->displayLabel());
    }

    public function testHydrateRecordFallsBackToNullWhenDisplayLabelOmittedOrNull(): void
    {
        $basePayload = [
            'id' => 'art_1',
            'entity_type' => 'node',
            'bundle' => 'article',
            'revision_id' => 'rev_1',
            'state' => 'draft',
            'fields' => [
                'title' => 'Fallback Title',
                'slug' => 'fallback-title',
            ],
            'created_at' => '2026-11-25T10:00:00+00:00',
            'updated_at' => '2026-11-25T10:05:00+00:00',
            'created_by' => 'usr_1',
            'updated_by' => 'usr_2',
        ];

        $omitted = EntityHydrator::hydrateRecord($basePayload);
        self::assertNull($omitted->displayLabel);
        self::assertSame('Fallback Title', $omitted->displayLabel());

        $explicitNull = EntityHydrator::hydrateRecord(array_merge($basePayload, ['display_label' => null]));
        self::assertNull($explicitNull->displayLabel);
        self::assertSame('Fallback Title', $explicitNull->displayLabel());
    }

    public function testHydrateRecordRejectsNonStringDisplayLabel(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('display_label');

        EntityHydrator::hydrateRecord([
            'id' => 'art_1',
            'entity_type' => 'node',
            'bundle' => 'article',
            'revision_id' => 'rev_1',
            'state' => 'draft',
            'display_label' => 12345,
            'fields' => ['title' => 'Test'],
            'created_at' => '2026-11-25T10:00:00+00:00',
            'updated_at' => '2026-11-25T10:05:00+00:00',
            'created_by' => 'usr_1',
            'updated_by' => 'usr_2',
        ]);
    }

    public function testHydrateRecordRejectsLegacyCamelCasePayload(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('entity_type');

        EntityHydrator::hydrateRecord([
            'id' => 'art_legacy',
            'entityType' => 'node',
            'bundle' => 'article',
            'revisionId' => 'rev_1',
            'state' => 'draft',
            'displayLabel' => 'Legacy',
            'fields' => ['title' => 'Legacy'],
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
                    'entity_type' => 'profile',
                    'bundle' => 'person',
                    'revision_id' => 'rev_1',
                    'state' => 'published',
                    'display_label' => 'Grace Hopper',
                    'fields' => ['first_name' => 'Grace', 'last_name' => 'Hopper'],
                    'created_at' => '2026-11-25T10:00:00+00:00',
                    'updated_at' => '2026-11-25T10:05:00+00:00',
                    'created_by' => 'usr_1',
                    'updated_by' => 'usr_1',
                ],
                [
                    'id' => 'person_2',
                    'entity_type' => 'profile',
                    'bundle' => 'person',
                    'revision_id' => 'rev_2',
                    'state' => 'draft',
                    'fields' => ['first_name' => 'Alan'],
                    'created_at' => '2026-11-25T10:00:00+00:00',
                    'updated_at' => '2026-11-25T10:05:00+00:00',
                    'created_by' => 'usr_1',
                    'updated_by' => 'usr_1',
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
