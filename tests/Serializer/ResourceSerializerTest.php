<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Serializer;

use DateTimeImmutable;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Api\Serializer\ResourceSerializer;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Workflow\WorkflowState;
use PHPUnit\Framework\TestCase;

final class ResourceSerializerTest extends TestCase
{
    public function testSerializesSingleEntityWithAndWithoutSparseFields(): void
    {
        $serializer = new ResourceSerializer();
        self::assertInstanceOf(ResourceSerializerInterface::class, $serializer);

        $entity = $this->makeRecord('ent_1', 'Hello World', 'hello-world');

        $full = $serializer->serializeEntity($entity);
        self::assertSame('content--article', $full->type);
        self::assertSame('ent_1', $full->id);
        self::assertSame([
            'title' => 'Hello World',
            'slug' => 'hello-world',
            'state' => 'published',
            'createdAt' => '2026-11-23T12:00:00+00:00',
            'updatedAt' => '2026-11-23T12:30:00+00:00',
            'createdBy' => 'usr_1',
            'updatedBy' => 'usr_2',
        ], $full->attributes);
        self::assertSame([
            'revisionId' => 'rev_1',
            'displayLabel' => 'Hello World',
        ], $full->meta);

        $sparse = $serializer->serializeEntity($entity, ['title', 'state']);
        self::assertSame([
            'title' => 'Hello World',
            'state' => 'published',
        ], $sparse->attributes);
        self::assertSame([
            'revisionId' => 'rev_1',
            'displayLabel' => 'Hello World',
        ], $sparse->meta);
    }

    public function testEmitsResolvedDisplayLabelInMetaWithoutAttributeCollisionEvenWithSparseFields(): void
    {
        $serializer = new ResourceSerializer();
        $entity = new EntityRecord(
            id: 'person_ada',
            entityType: 'profile',
            bundle: 'person',
            revisionId: 'rev_9',
            state: WorkflowState::Published,
            fields: [
                'first_name' => 'Ada',
                'last_name' => 'Lovelace',
                'slug' => 'ada-lovelace',
                'displayLabel' => 'User-defined attribute value',
            ],
            createdAt: new DateTimeImmutable('2026-11-25T10:00:00+00:00'),
            updatedAt: new DateTimeImmutable('2026-11-25T10:30:00+00:00'),
            createdBy: 'usr_1',
            updatedBy: 'usr_2',
            displayLabel: 'Ada Lovelace',
        );

        $full = $serializer->serializeEntity($entity);
        self::assertSame('User-defined attribute value', $full->attributes['displayLabel']);
        self::assertSame([
            'revisionId' => 'rev_9',
            'displayLabel' => 'Ada Lovelace',
        ], $full->meta);

        $sparse = $serializer->serializeEntity($entity, ['slug']);
        self::assertSame(['slug' => 'ada-lovelace'], $sparse->attributes);
        self::assertSame([
            'revisionId' => 'rev_9',
            'displayLabel' => 'Ada Lovelace',
        ], $sparse->meta);
    }

    public function testSerializesMiddleCollectionPageWithPreservedQueryLinks(): void
    {
        $serializer = new ResourceSerializer();
        $page = new EntityPage(
            items: [
                $this->makeRecord('ent_3', 'Third', 'third'),
                $this->makeRecord('ent_4', 'Fourth', 'fourth'),
            ],
            total: 7,
            limit: 2,
            offset: 2,
        );

        $query = new ApiQuery(
            filters: ['state' => 'published'],
            sort: [['field' => 'created_at', 'direction' => 'desc'], ['field' => 'title', 'direction' => 'asc']],
            limit: 2,
            offset: 2,
            sparseFields: ['article' => ['title']],
            include: ['author'],
        );

        $included = [new ResourceObject('user--user', 'usr_1', ['displayName' => 'Alice'])];
        $document = $serializer->serializeCollection($page, '/api/v1/content/content/article', $query, $included);

        self::assertIsArray($document->data);
        self::assertCount(2, $document->data);
        self::assertSame(['title' => 'Third'], $document->data[0]->attributes);
        self::assertSame($included, $document->included);
        self::assertSame([
            'total' => 7,
            'limit' => 2,
            'offset' => 2,
        ], $document->meta);

        self::assertArrayHasKey('self', $document->links);
        self::assertArrayHasKey('first', $document->links);
        self::assertArrayHasKey('prev', $document->links);
        self::assertArrayHasKey('next', $document->links);
        self::assertArrayHasKey('last', $document->links);

        self::assertIsString($document->links['self']);
        self::assertIsString($document->links['first']);
        self::assertIsString($document->links['prev']);
        self::assertIsString($document->links['next']);
        self::assertIsString($document->links['last']);

        self::assertStringContainsString('page%5Boffset%5D=2', $document->links['self']);
        self::assertStringContainsString('page%5Boffset%5D=0', $document->links['first']);
        self::assertStringContainsString('page%5Boffset%5D=0', $document->links['prev']);
        self::assertStringContainsString('page%5Boffset%5D=4', $document->links['next']);
        self::assertStringContainsString('page%5Boffset%5D=6', $document->links['last']);
        self::assertStringContainsString('sort=-created_at%2Ctitle', $document->links['self']);
        self::assertStringContainsString('include=author', $document->links['self']);
    }

    public function testSerializesFirstLastAndEmptyCollectionLinksCorrectly(): void
    {
        $serializer = new ResourceSerializer();

        // First page: no prev, has next
        $firstPage = new EntityPage(
            items: [$this->makeRecord('ent_1', 'One', 'one')],
            total: 4,
            limit: 2,
            offset: 0,
        );
        $firstDoc = $serializer->serializeCollection(
            $firstPage,
            '/api/v1/content/content/article',
            new ApiQuery(limit: 2, offset: 0, sparseFields: ['content--article' => ['slug']]),
        );
        self::assertArrayNotHasKey('prev', $firstDoc->links);
        self::assertArrayHasKey('next', $firstDoc->links);
        self::assertIsString($firstDoc->links['next']);
        self::assertIsString($firstDoc->links['last']);
        self::assertStringContainsString('page%5Boffset%5D=2', $firstDoc->links['next']);
        self::assertStringContainsString('page%5Boffset%5D=2', $firstDoc->links['last']);
        self::assertIsArray($firstDoc->data);
        self::assertSame(['slug' => 'one'], $firstDoc->data[0]->attributes);

        // Last page: has prev (clamped >= 0), no next
        $lastPage = new EntityPage(
            items: [$this->makeRecord('ent_4', 'Four', 'four')],
            total: 4,
            limit: 2,
            offset: 2,
        );
        $lastDoc = $serializer->serializeCollection(
            $lastPage,
            '/api/v1/content/content/article',
            new ApiQuery(limit: 2, offset: 2),
        );
        self::assertArrayHasKey('prev', $lastDoc->links);
        self::assertArrayNotHasKey('next', $lastDoc->links);

        // Partial offset prev clamping (offset=1, limit=3 => prev offset=0)
        $partialPage = new EntityPage(
            items: [$this->makeRecord('ent_2', 'Two', 'two')],
            total: 2,
            limit: 3,
            offset: 1,
        );
        $partialDoc = $serializer->serializeCollection(
            $partialPage,
            '/api/v1/content/content/article',
            new ApiQuery(limit: 3, offset: 1),
        );
        self::assertIsString($partialDoc->links['prev']);
        self::assertStringContainsString('page%5Boffset%5D=0', $partialDoc->links['prev']);
        self::assertArrayNotHasKey('next', $partialDoc->links);

        // Empty page: total=0 => last offset 0, no prev, no next
        $emptyPage = new EntityPage(items: [], total: 0, limit: 10, offset: 0);
        $emptyDoc = $serializer->serializeCollection(
            $emptyPage,
            '/api/v1/content/content/article',
            new ApiQuery(limit: 10, offset: 0),
        );
        self::assertSame([], $emptyDoc->data);
        self::assertArrayNotHasKey('prev', $emptyDoc->links);
        self::assertArrayNotHasKey('next', $emptyDoc->links);
        self::assertIsString($emptyDoc->links['last']);
        self::assertStringContainsString('page%5Boffset%5D=0', $emptyDoc->links['last']);
    }

    private function makeRecord(string $id, string $title, string $slug): EntityRecord
    {
        return new EntityRecord(
            id: $id,
            entityType: 'content',
            bundle: 'article',
            revisionId: 'rev_1',
            state: WorkflowState::Published,
            fields: ['title' => $title, 'slug' => $slug],
            createdAt: new DateTimeImmutable('2026-11-23T12:00:00+00:00'),
            updatedAt: new DateTimeImmutable('2026-11-23T12:30:00+00:00'),
            createdBy: 'usr_1',
            updatedBy: 'usr_2',
        );
    }
}
