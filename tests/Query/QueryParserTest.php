<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Query;

use InvalidArgumentException;
use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Query\QueryParser;
use PhrameCms\Core\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

final class QueryParserTest extends TestCase
{
    public function testImplementsContractAndParsesDefaultQuery(): void
    {
        $parser = new QueryParser();
        self::assertInstanceOf(QueryParserInterface::class, $parser);

        $query = $parser->parse([]);

        self::assertSame([], $query->filters);
        self::assertSame([], $query->sort);
        self::assertSame(50, $query->limit);
        self::assertSame(0, $query->offset);
        self::assertSame([], $query->sparseFields);
        self::assertSame([], $query->include);
        self::assertFalse($query->dryRun);
    }

    public function testParsesFullJsonApiQueryParameters(): void
    {
        $parser = new QueryParser(defaultLimit: 20, maxLimit: 100);

        $query = $parser->parse([
            'filter' => [
                'state' => 'published',
                'created_at' => ['gte' => '2026-01-01'],
                'tag' => ['php', 'cms'],
            ],
            'sort' => ' -created_at , title , +slug ',
            'page' => [
                'limit' => '25',
                'offset' => '50',
            ],
            'fields' => [
                'article' => ' title, slug , title ',
                'user--user' => 'displayName',
            ],
            'include' => ' author , tags , author ',
            'dry_run' => 'TRUE',
        ]);

        self::assertSame([
            'state' => 'published',
            'created_at' => ['gte' => '2026-01-01'],
            'tag' => ['php', 'cms'],
        ], $query->filters);
        self::assertSame([
            ['field' => 'created_at', 'direction' => 'desc'],
            ['field' => 'title', 'direction' => 'asc'],
            ['field' => 'slug', 'direction' => 'asc'],
        ], $query->sort);
        self::assertSame(25, $query->limit);
        self::assertSame(50, $query->offset);
        self::assertSame([
            'article' => ['title', 'slug'],
            'user--user' => ['displayName'],
        ], $query->sparseFields);
        self::assertSame(['author', 'tags'], $query->include);
        self::assertTrue($query->dryRun);
    }

    public function testParsesDryRunVariantsAndIntegerPagination(): void
    {
        $parser = new QueryParser(defaultLimit: 10, maxLimit: 50);

        self::assertTrue($parser->parse(['dry_run' => true])->dryRun);
        self::assertFalse($parser->parse(['dry_run' => false])->dryRun);
        self::assertTrue($parser->parse(['dry_run' => 1])->dryRun);
        self::assertFalse($parser->parse(['dry_run' => 0])->dryRun);
        self::assertTrue($parser->parse(['dry_run' => '1'])->dryRun);
        self::assertFalse($parser->parse(['dry_run' => '0'])->dryRun);
        self::assertFalse($parser->parse(['dry_run' => 'false'])->dryRun);

        $boundary = $parser->parse(['page' => ['limit' => 50, 'offset' => 0]]);
        self::assertSame(50, $boundary->limit);
        self::assertSame(0, $boundary->offset);

        $minLimit = $parser->parse(['page' => ['limit' => 1]]);
        self::assertSame(1, $minLimit->limit);
    }

    public function testConstructorRejectsInvalidLimitBounds(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new QueryParser(defaultLimit: 0, maxLimit: 10);
    }

    public function testConstructorRejectsMaxLimitSmallerThanDefault(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new QueryParser(defaultLimit: 20, maxLimit: 10);
    }

    public function testRejectsInvalidFilterAndSortParameters(): void
    {
        $parser = new QueryParser();

        try {
            $parser->parse([
                'filter' => 'published',
                'sort' => '-',
            ]);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $errors = $e->validationResult()->errorsByPath();
            self::assertArrayHasKey('filter', $errors);
            self::assertArrayHasKey('sort', $errors);
        }

        try {
            $parser->parse([
                'filter' => ['' => 'value'],
                'sort' => 'title,',
            ]);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $errors = $e->validationResult()->errorsByPath();
            self::assertArrayHasKey('filter', $errors);
            self::assertArrayHasKey('sort', $errors);
        }

        try {
            $parser->parse(['sort' => '   ']);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('sort', $e->validationResult()->errorsByPath());
        }

        try {
            $parser->parse(['sort' => ['title']]);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('sort', $e->validationResult()->errorsByPath());
        }

        try {
            $parser->parse(['sort' => '+']);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('sort', $e->validationResult()->errorsByPath());
        }
    }

    public function testRejectsOutOfBoundsOrMalformedPaginationFieldsIncludeAndDryRun(): void
    {
        $parser = new QueryParser(defaultLimit: 25, maxLimit: 100);

        try {
            $parser->parse([
                'page' => ['limit' => '101', 'offset' => '-1'],
                'fields' => ['article' => 'title,,slug'],
                'include' => 'author,,tags',
                'dry_run' => 'maybe',
            ]);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $errors = $e->validationResult()->errorsByPath();
            self::assertArrayHasKey('page.limit', $errors);
            self::assertArrayHasKey('page.offset', $errors);
            self::assertArrayHasKey('fields.article', $errors);
            self::assertArrayHasKey('include', $errors);
            self::assertArrayHasKey('dry_run', $errors);
        }

        foreach ([
            ['page' => ['limit' => '0']],
            ['page' => ['limit' => 'abc']],
            ['page' => ['limit' => 1.5]],
            ['page' => ['offset' => 'abc']],
            ['page' => 'invalid'],
            ['fields' => 'invalid'],
            ['fields' => ['' => 'title']],
            ['fields' => ['article' => '   ']],
            ['include' => ''],
            ['include' => ['author']],
            ['dry_run' => 2],
        ] as $invalidParams) {
            try {
                $parser->parse($invalidParams);
                self::fail('Expected ValidationException for: ' . json_encode($invalidParams, JSON_THROW_ON_ERROR));
            } catch (ValidationException $e) {
                self::assertNotEmpty($e->errors());
            }
        }
    }
}
