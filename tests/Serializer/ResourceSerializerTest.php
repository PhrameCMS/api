<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Serializer;

use DateTimeImmutable;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Api\Serializer\ResourceSerializer;
use PhrameCms\Api\Tests\Http\TestApiHarness;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Schema\BundleDefinition;
use PhrameCms\Entity\Schema\EntityTypeDefinition;
use PhrameCms\Entity\Schema\FieldInstanceDefinition;
use PhrameCms\Entity\Schema\FieldStorageDefinition;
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
            'created_at' => '2026-11-23T12:00:00+00:00',
            'updated_at' => '2026-11-23T12:30:00+00:00',
            'created_by' => 'usr_1',
            'updated_by' => 'usr_2',
        ], $full->attributes);
        self::assertSame([
            'revision_id' => 'rev_1',
            'display_label' => 'Hello World',
        ], $full->meta);

        $sparse = $serializer->serializeEntity($entity, ['title', 'state']);
        self::assertSame([
            'title' => 'Hello World',
            'state' => 'published',
        ], $sparse->attributes);
        self::assertSame([
            'revision_id' => 'rev_1',
            'display_label' => 'Hello World',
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
                'display_label' => 'User-defined attribute value',
            ],
            createdAt: new DateTimeImmutable('2026-11-25T10:00:00+00:00'),
            updatedAt: new DateTimeImmutable('2026-11-25T10:30:00+00:00'),
            createdBy: 'usr_1',
            updatedBy: 'usr_2',
            displayLabel: 'Ada Lovelace',
        );

        $full = $serializer->serializeEntity($entity);
        self::assertSame('User-defined attribute value', $full->attributes['display_label']);
        self::assertSame([
            'revision_id' => 'rev_9',
            'display_label' => 'Ada Lovelace',
        ], $full->meta);

        $sparse = $serializer->serializeEntity($entity, ['slug']);
        self::assertSame(['slug' => 'ada-lovelace'], $sparse->attributes);
        self::assertSame([
            'revision_id' => 'rev_9',
            'display_label' => 'Ada Lovelace',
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

        self::assertSame(
            '/api/v1/content/content/article?filter%5Bstate%5D=published&sort=-created_at%2Ctitle&fields%5Barticle%5D=title&include=author&page%5Blimit%5D=2&page%5Boffset%5D=2',
            $document->links['self'],
        );
        self::assertSame(
            '/api/v1/content/content/article?filter%5Bstate%5D=published&sort=-created_at%2Ctitle&fields%5Barticle%5D=title&include=author&page%5Blimit%5D=2&page%5Boffset%5D=0',
            $document->links['first'],
        );
        self::assertSame(
            '/api/v1/content/content/article?filter%5Bstate%5D=published&sort=-created_at%2Ctitle&fields%5Barticle%5D=title&include=author&page%5Blimit%5D=2&page%5Boffset%5D=0',
            $document->links['prev'],
        );
        self::assertSame(
            '/api/v1/content/content/article?filter%5Bstate%5D=published&sort=-created_at%2Ctitle&fields%5Barticle%5D=title&include=author&page%5Blimit%5D=2&page%5Boffset%5D=4',
            $document->links['next'],
        );
        self::assertSame(
            '/api/v1/content/content/article?filter%5Bstate%5D=published&sort=-created_at%2Ctitle&fields%5Barticle%5D=title&include=author&page%5Blimit%5D=2&page%5Boffset%5D=6',
            $document->links['last'],
        );

        // Default serializeCollection() uses publicView: false and retains created_by/updated_by
        $defaultAuthDoc = $serializer->serializeCollection($page, '/api/v1/content/content/article', new ApiQuery());
        self::assertIsArray($defaultAuthDoc->data);
        self::assertSame('usr_1', $defaultAuthDoc->data[0]->attributes['created_by']);
        self::assertSame('usr_2', $defaultAuthDoc->data[0]->attributes['updated_by']);
    }

    public function testSerializesCollectionLinksPreservingAnyOfFilters(): void
    {
        $serializer = new ResourceSerializer();
        $parser = new QueryParser();
        $page = new EntityPage(
            items: [$this->makeRecord('ent_1', 'Oak Tree', 'oak-tree')],
            total: 3,
            limit: 1,
            offset: 1,
        );

        $query = new ApiQuery(
            filters: ['state' => 'published'],
            sort: [['field' => 'title', 'direction' => 'asc']],
            limit: 1,
            offset: 1,
            anyOf: [
                ['title' => ['contains' => 'oak']],
                ['slug' => ['contains' => 'oak']],
            ],
        );

        $document = $serializer->serializeCollection($page, '/api/v1/content/content/article', $query);
        self::assertIsString($document->links['next']);
        self::assertSame(
            '/api/v1/content/content/article?filter%5Bstate%5D=published&filter%5Bany_of%5D%5B0%5D%5Btitle%5D%5Bcontains%5D=oak&filter%5Bany_of%5D%5B1%5D%5Bslug%5D%5Bcontains%5D=oak&sort=title&page%5Blimit%5D=1&page%5Boffset%5D=2',
            $document->links['next'],
        );

        // Round-trip the generated pagination link query string back through QueryParser
        $queryString = parse_url($document->links['next'], PHP_URL_QUERY);
        self::assertIsString($queryString);
        parse_str($queryString, $rawParams);
        /** @var array<string, mixed> $typedParams */
        $typedParams = [];
        foreach ($rawParams as $k => $v) {
            $typedParams[(string) $k] = $v;
        }
        $reparsed = $parser->parse($typedParams);
        self::assertSame(['state' => 'published'], $reparsed->filters);
        self::assertSame($query->anyOf, $reparsed->anyOf);
        self::assertSame(1, $reparsed->limit);
        self::assertSame(2, $reparsed->offset);

        // Also works when only any_of is present without top-level filters
        $anyOfOnlyQuery = new ApiQuery(
            limit: 1,
            offset: 0,
            anyOf: [['title' => ['contains' => 'oak']]],
        );
        $anyOfOnlyDoc = $serializer->serializeCollection($page, '/api/v1/content/content/article', $anyOfOnlyQuery);
        self::assertSame(
            '/api/v1/content/content/article?filter%5Bany_of%5D%5B0%5D%5Btitle%5D%5Bcontains%5D=oak&page%5Blimit%5D=1&page%5Boffset%5D=1',
            $anyOfOnlyDoc->links['self'],
        );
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

    public function testPublicViewRedactsActorFieldsAndApiVisibleFalseFields(): void
    {
        $harness = new TestApiHarness();
        $registry = $harness->kernel->container()->get(EntitySchemaRegistryInterface::class);
        self::assertInstanceOf(EntitySchemaRegistryInterface::class, $registry);

        $registry->saveEntityType(new EntityTypeDefinition('content', 'Content'));
        $registry->saveBundle(new BundleDefinition('content', 'article', 'Article'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'title', 'string'));
        $registry->saveFieldStorage(new FieldStorageDefinition('content', 'secret_notes', 'string'));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'title', 'Title', apiVisible: true));
        $registry->saveFieldInstance(new FieldInstanceDefinition('content', 'article', 'secret_notes', 'Secret Notes', apiVisible: false));

        $serializer = new ResourceSerializer($registry);

        $entity = new EntityRecord(
            id: 'ent_pub',
            entityType: 'content',
            bundle: 'article',
            revisionId: 'rev_2',
            state: WorkflowState::Published,
            fields: [
                'title' => 'Public Title',
                'secret_notes' => 'Top Secret',
            ],
            createdAt: new DateTimeImmutable('2026-11-23T12:00:00+00:00'),
            updatedAt: new DateTimeImmutable('2026-11-23T12:30:00+00:00'),
            createdBy: 'usr_admin',
            updatedBy: 'usr_editor',
        );

        // Authenticated view keeps created_by/updated_by, but strips apiVisible: false
        $authResource = $serializer->serializeEntity($entity);
        self::assertSame([
            'title' => 'Public Title',
            'state' => 'published',
            'created_at' => '2026-11-23T12:00:00+00:00',
            'updated_at' => '2026-11-23T12:30:00+00:00',
            'created_by' => 'usr_admin',
            'updated_by' => 'usr_editor',
        ], $authResource->attributes);

        // Public view strips created_by, updated_by, and apiVisible: false
        $publicResource = $serializer->serializeEntity($entity, publicView: true);
        self::assertSame([
            'title' => 'Public Title',
            'state' => 'published',
            'created_at' => '2026-11-23T12:00:00+00:00',
            'updated_at' => '2026-11-23T12:30:00+00:00',
        ], $publicResource->attributes);

        // Sparse fieldsets cannot revive stripped fields
        $sparsePublic = $serializer->serializeEntity(
            $entity,
            ['title', 'secret_notes', 'created_by', 'updated_by'],
            publicView: true,
        );
        self::assertSame(['title' => 'Public Title'], $sparsePublic->attributes);

        // Collection respects publicView and caches hidden fields per bundle
        $page = new EntityPage(items: [$entity], total: 1, limit: 10, offset: 0);
        $collection = $serializer->serializeCollection(
            $page,
            '/api/v1/content/content/article',
            new ApiQuery(limit: 10, offset: 0),
            publicView: true,
        );
        self::assertIsArray($collection->data);
        self::assertCount(1, $collection->data);
        self::assertArrayNotHasKey('created_by', $collection->data[0]->attributes);
        self::assertArrayNotHasKey('updated_by', $collection->data[0]->attributes);
        self::assertArrayNotHasKey('secret_notes', $collection->data[0]->attributes);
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
