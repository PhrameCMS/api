<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Query;

use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Core\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

final class ApiQueryTest extends TestCase
{
    public function testDefaultsAndExplicitSerialization(): void
    {
        $defaults = new ApiQuery();

        self::assertSame([
            'filters' => [],
            'sort' => [],
            'limit' => 50,
            'offset' => 0,
            'sparse_fields' => [],
            'include' => [],
            'dry_run' => false,
        ], $defaults->toArray());
        self::assertSame($defaults->toArray(), $defaults->jsonSerialize());

        $query = new ApiQuery(
            filters: ['status' => 'published'],
            sort: [['field' => 'created_at', 'direction' => 'desc']],
            limit: 1,
            offset: 0,
            sparseFields: ['article' => ['title', 'slug']],
            include: ['author', 'tags'],
            dryRun: true,
        );

        $expected = [
            'filters' => ['status' => 'published'],
            'sort' => [['field' => 'created_at', 'direction' => 'desc']],
            'limit' => 1,
            'offset' => 0,
            'sparse_fields' => ['article' => ['title', 'slug']],
            'include' => ['author', 'tags'],
            'dry_run' => true,
        ];

        self::assertSame($expected, $query->toArray());
        self::assertSame($expected, $query->jsonSerialize());
        self::assertSame(
            json_encode($expected, JSON_THROW_ON_ERROR),
            json_encode($query, JSON_THROW_ON_ERROR),
        );
    }

    public function testRejectsInvalidLimitOffsetAndSortFieldsWithValidationException(): void
    {
        try {
            new ApiQuery(
                sort: [['field' => '   ', 'direction' => 'asc']],
                limit: 0,
                offset: -1,
            );
            self::fail('Expected ValidationException for invalid query bounds.');
        } catch (ValidationException $e) {
            $errorsByPath = $e->validationResult()->errorsByPath();
            self::assertArrayHasKey('page.limit', $errorsByPath);
            self::assertArrayHasKey('page.offset', $errorsByPath);
            self::assertArrayHasKey('sort.0.field', $errorsByPath);
            self::assertCount(3, $e->errors());
        }
    }
}
