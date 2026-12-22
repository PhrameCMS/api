<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Query;

use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Entity\Model\EntityQuery;
use PHPUnit\Framework\TestCase;

final class ApiQueryTest extends TestCase
{
    public function testDefaultsAndExplicitSerialization(): void
    {
        $defaults = new ApiQuery();

        self::assertSame([
            'filters' => [],
            'any_of' => [],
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
            anyOf: [
                ['title' => ['contains' => 'oak']],
                ['slug' => ['contains' => 'oak']],
            ],
        );

        $expected = [
            'filters' => ['status' => 'published'],
            'any_of' => [
                ['title' => ['contains' => 'oak']],
                ['slug' => ['contains' => 'oak']],
            ],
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

    public function testRejectsInvalidAnyOfInvariantsWithValidationException(): void
    {
        $tenBranches = [];
        for ($i = 0; $i < EntityQuery::MAX_ANY_OF_BRANCHES; $i++) {
            $tenBranches[] = ['title' => 'branch_' . $i];
        }
        $atCap = new ApiQuery(anyOf: $tenBranches);
        self::assertCount(EntityQuery::MAX_ANY_OF_BRANCHES, $atCap->anyOf);

        $elevenBranches = [...$tenBranches, ['title' => 'overflow']];
        try {
            new ApiQuery(anyOf: $elevenBranches);
            self::fail('Expected ValidationException for >10 anyOf branches.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(1, $errors);
            self::assertSame('filter.any_of', $errors[0]->path);
            self::assertSame('maxItems', $errors[0]->keyword);
            self::assertSame('Query parameter "filter[any_of]" supports at most 10 branches, got 11.', $errors[0]->message);
        }

        try {
            /** @phpstan-ignore argument.type */
            new ApiQuery(anyOf: [
                [],
                ['oak'],
                ['   ' => 'oak', 0 => 'int-key'],
                ['any_of' => [['title' => 'oak']]],
                ['anyOf' => [['title' => 'oak']]],
            ]);
            self::fail('Expected ValidationException for invalid anyOf branch structures.');
        } catch (ValidationException $e) {
            self::assertCount(6, $e->errors());
            self::assertSame('filter.any_of.0', $e->errors()[0]->path);
            self::assertSame('minProperties', $e->errors()[0]->keyword);
            self::assertSame('filter.any_of.1', $e->errors()[1]->path);
            self::assertSame('type', $e->errors()[1]->keyword);
            self::assertSame('filter.any_of.2', $e->errors()[2]->path);
            self::assertSame('key', $e->errors()[2]->keyword);
            self::assertSame('filter.any_of.2', $e->errors()[3]->path);
            self::assertSame('key', $e->errors()[3]->keyword);
            self::assertSame('filter.any_of.3.any_of', $e->errors()[4]->path);
            self::assertSame('additionalProperties', $e->errors()[4]->keyword);
            self::assertSame('filter.any_of.4.anyOf', $e->errors()[5]->path);
            self::assertSame('additionalProperties', $e->errors()[5]->keyword);
        }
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
