<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Document;

use InvalidArgumentException;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PHPUnit\Framework\TestCase;

final class JsonApiDocumentTest extends TestCase
{
    public function testResourceObjectMinimalAndFullSerialization(): void
    {
        $minimal = new ResourceObject(type: 'content--article', id: 'ent_1');

        self::assertSame([
            'type' => 'content--article',
            'id' => 'ent_1',
        ], $minimal->toArray());
        self::assertSame($minimal->toArray(), $minimal->jsonSerialize());
        self::assertSame(
            '{"type":"content--article","id":"ent_1"}',
            json_encode($minimal, JSON_THROW_ON_ERROR),
        );

        $full = new ResourceObject(
            type: 'content--article',
            id: 'ent_2',
            attributes: ['title' => 'Hello PhrameCMS', 'state' => 'published'],
            relationships: [
                'author' => [
                    'data' => ['type' => 'user--user', 'id' => 'usr_1'],
                ],
            ],
            meta: ['revision_id' => 'rev_5'],
        );

        $expectedFull = [
            'type' => 'content--article',
            'id' => 'ent_2',
            'attributes' => ['title' => 'Hello PhrameCMS', 'state' => 'published'],
            'relationships' => [
                'author' => [
                    'data' => ['type' => 'user--user', 'id' => 'usr_1'],
                ],
            ],
            'meta' => ['revision_id' => 'rev_5'],
        ];

        self::assertSame($expectedFull, $full->toArray());
        self::assertSame($expectedFull, $full->jsonSerialize());
        self::assertSame(
            json_encode($expectedFull, JSON_THROW_ON_ERROR),
            json_encode($full, JSON_THROW_ON_ERROR),
        );
    }

    public function testResourceObjectRejectsEmptyType(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('ResourceObject type must not be empty.');

        new ResourceObject(type: '   ', id: 'ent_1');
    }

    public function testSingleResourceDocumentSerialization(): void
    {
        $primary = new ResourceObject(
            type: 'content--article',
            id: 'ent_1',
            attributes: ['title' => 'First Post'],
            relationships: [
                'author' => ['data' => ['type' => 'user--user', 'id' => 'usr_7']],
            ],
        );

        $minimalDoc = new JsonApiDocument(data: $primary);

        self::assertSame([
            'data' => [
                'type' => 'content--article',
                'id' => 'ent_1',
                'attributes' => ['title' => 'First Post'],
                'relationships' => [
                    'author' => ['data' => ['type' => 'user--user', 'id' => 'usr_7']],
                ],
            ],
        ], $minimalDoc->toArray());

        $author = new ResourceObject(
            type: 'user--user',
            id: 'usr_7',
            attributes: ['displayName' => 'Alice'],
        );

        $fullDoc = new JsonApiDocument(
            data: $primary,
            included: [$author],
            meta: ['apiVersion' => '1.0'],
            links: ['self' => '/api/v1/content/content/article/ent_1'],
        );

        $expected = [
            'data' => $primary->toArray(),
            'included' => [$author->toArray()],
            'meta' => ['apiVersion' => '1.0'],
            'links' => ['self' => '/api/v1/content/content/article/ent_1'],
        ];

        self::assertSame($expected, $fullDoc->toArray());
        self::assertSame($expected, $fullDoc->jsonSerialize());
        self::assertSame(
            json_encode($expected, JSON_THROW_ON_ERROR),
            json_encode($fullDoc, JSON_THROW_ON_ERROR),
        );
    }

    public function testCollectionDocumentSerializationWithMetaLinksAndIncluded(): void
    {
        $articleOne = new ResourceObject(
            type: 'content--article',
            id: 'ent_1',
            attributes: ['title' => 'Post 1'],
            relationships: [
                'tags' => [
                    'data' => [
                        ['type' => 'taxonomy--tag', 'id' => 'tag_php'],
                    ],
                ],
            ],
        );
        $articleTwo = new ResourceObject(
            type: 'content--article',
            id: 'ent_2',
            attributes: ['title' => 'Post 2'],
        );
        $tag = new ResourceObject(
            type: 'taxonomy--tag',
            id: 'tag_php',
            attributes: ['name' => 'PHP 8.5'],
        );

        $document = new JsonApiDocument(
            data: [$articleOne, $articleTwo],
            included: [$tag],
            meta: ['total' => 12, 'limit' => 2, 'offset' => 2],
            links: [
                'self' => '/api/v1/content/content/article?page[limit]=2&page[offset]=2',
                'first' => '/api/v1/content/content/article?page[limit]=2&page[offset]=0',
                'prev' => '/api/v1/content/content/article?page[limit]=2&page[offset]=0',
                'next' => '/api/v1/content/content/article?page[limit]=2&page[offset]=4',
                'last' => '/api/v1/content/content/article?page[limit]=2&page[offset]=10',
            ],
        );

        $expected = [
            'data' => [$articleOne->toArray(), $articleTwo->toArray()],
            'included' => [$tag->toArray()],
            'meta' => ['total' => 12, 'limit' => 2, 'offset' => 2],
            'links' => [
                'self' => '/api/v1/content/content/article?page[limit]=2&page[offset]=2',
                'first' => '/api/v1/content/content/article?page[limit]=2&page[offset]=0',
                'prev' => '/api/v1/content/content/article?page[limit]=2&page[offset]=0',
                'next' => '/api/v1/content/content/article?page[limit]=2&page[offset]=4',
                'last' => '/api/v1/content/content/article?page[limit]=2&page[offset]=10',
            ],
        ];

        self::assertSame($expected, $document->toArray());
        self::assertSame($expected, $document->jsonSerialize());
        self::assertSame(
            json_encode($expected, JSON_THROW_ON_ERROR),
            json_encode($document, JSON_THROW_ON_ERROR),
        );
    }

    public function testEmptyCollectionAndNullPrimaryDataSerialization(): void
    {
        $emptyCollection = new JsonApiDocument(
            data: [],
            meta: ['total' => 0],
            links: ['self' => '/api/v1/content/content/article'],
        );

        self::assertSame([
            'data' => [],
            'meta' => ['total' => 0],
            'links' => ['self' => '/api/v1/content/content/article'],
        ], $emptyCollection->toArray());
        self::assertSame(
            '{"data":[],"meta":{"total":0},"links":{"self":"\/api\/v1\/content\/content\/article"}}',
            json_encode($emptyCollection, JSON_THROW_ON_ERROR),
        );

        $nullPrimary = new JsonApiDocument(data: null);

        self::assertSame(['data' => null], $nullPrimary->toArray());
        self::assertSame('{"data":null}', json_encode($nullPrimary, JSON_THROW_ON_ERROR));
    }
}
