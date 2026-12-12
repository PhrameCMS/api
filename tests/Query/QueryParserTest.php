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

    public function testRejectsUnrecognizedTopLevelQueryParametersWithActionableHints(): void
    {
        $parser = new QueryParser();

        $cases = [
            'limit' => [
                'params' => ['limit' => '3'],
                'path' => 'limit',
                'message' => 'Unrecognized query parameter "limit". Use "page[limit]" instead of "limit".',
            ],
            'offset' => [
                'params' => ['offset' => '10'],
                'path' => 'offset',
                'message' => 'Unrecognized query parameter "offset". Use "page[offset]" instead of "offset".',
            ],
            'filters' => [
                'params' => ['filters' => ['state' => 'published']],
                'path' => 'filters',
                'message' => 'Unrecognized query parameter "filters". Use "filter[...]" instead of "filters".',
            ],
            'unknown' => [
                'params' => ['foo' => 'bar'],
                'path' => 'foo',
                'message' => 'Unrecognized query parameter "foo". Supported query parameters: filter, sort, page, fields, include, dry_run.',
            ],
        ];

        foreach ($cases as $name => $case) {
            try {
                $parser->parse($case['params']);
                self::fail(sprintf('Expected ValidationException for case "%s".', $name));
            } catch (ValidationException $e) {
                $errors = $e->errors();
                self::assertCount(1, $errors);
                self::assertSame($case['path'], $errors[0]->path);
                self::assertSame($case['message'], $errors[0]->message);
                self::assertSame('additionalProperties', $errors[0]->keyword);
            }
        }
    }

    public function testRejectsUnrecognizedQueryParametersCombinedWithValidParameters(): void
    {
        $parser = new QueryParser();

        try {
            $parser->parse([
                'filter' => ['state' => 'published'],
                'limit' => '3',
                'offset' => '10',
                'foo' => 'bar',
            ]);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $errorsByPath = $e->validationResult()->errorsByPath();
            self::assertSame(
                ['Unrecognized query parameter "limit". Use "page[limit]" instead of "limit".'],
                $errorsByPath['limit'] ?? null,
            );
            self::assertSame(
                ['Unrecognized query parameter "offset". Use "page[offset]" instead of "offset".'],
                $errorsByPath['offset'] ?? null,
            );
            self::assertSame(
                ['Unrecognized query parameter "foo". Supported query parameters: filter, sort, page, fields, include, dry_run.'],
                $errorsByPath['foo'] ?? null,
            );
            self::assertCount(3, $e->errors());
        }
    }

    public function testRejectsUnrecognizedPaginationSubKeysWithActionableHints(): void
    {
        $parser = new QueryParser();

        foreach ([
            'size' => ['params' => ['page' => ['size' => '5']], 'subKey' => 'size'],
            'number' => ['params' => ['page' => ['number' => '2']], 'subKey' => 'number'],
            'numeric_index' => ['params' => ['page' => ['5']], 'subKey' => '0'],
        ] as $name => $case) {
            try {
                $parser->parse($case['params']);
                self::fail(sprintf('Expected ValidationException for pagination case "%s".', $name));
            } catch (ValidationException $e) {
                $errors = $e->errors();
                self::assertCount(1, $errors);
                self::assertSame('page.' . $case['subKey'], $errors[0]->path);
                self::assertSame(
                    sprintf(
                        'Unrecognized pagination parameter "page[%s]". Supported pagination parameters: "page[limit]" and "page[offset]".',
                        $case['subKey'],
                    ),
                    $errors[0]->message,
                );
                self::assertSame('additionalProperties', $errors[0]->keyword);
            }
        }

        // Valid pagination sub-key followed by unknown sub-key still rejects the unknown key
        try {
            $parser->parse([
                'page' => [
                    'limit' => '10',
                    'size' => '5',
                    'number' => '2',
                ],
            ]);
            self::fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $errorsByPath = $e->validationResult()->errorsByPath();
            self::assertArrayNotHasKey('page.limit', $errorsByPath);
            self::assertSame(
                ['Unrecognized pagination parameter "page[size]". Supported pagination parameters: "page[limit]" and "page[offset]".'],
                $errorsByPath['page.size'] ?? null,
            );
            self::assertSame(
                ['Unrecognized pagination parameter "page[number]". Supported pagination parameters: "page[limit]" and "page[offset]".'],
                $errorsByPath['page.number'] ?? null,
            );
            self::assertCount(2, $e->errors());
        }
    }

    public function testEnforcesConfigurableSortAndIncludeCaps(): void
    {
        $parser = new QueryParser(defaultLimit: 10, maxLimit: 50, maxSortClauses: 2, maxIncludes: 2);

        // At boundary -> succeeds (duplicates in include are deduplicated before cap check)
        $atCap = $parser->parse([
            'sort' => 'title,-createdAt',
            'include' => 'author,tags,author',
        ]);
        self::assertCount(2, $atCap->sort);
        self::assertSame(['author', 'tags'], $atCap->include);

        // Exceeding sort & include caps -> ValidationException with maxItems
        try {
            $parser->parse([
                'sort' => 'title,-createdAt,slug',
                'include' => 'author,tags,category',
            ]);
            self::fail('Expected ValidationException when exceeding sort and include caps.');
        } catch (ValidationException $e) {
            $errorsByPath = $e->validationResult()->errorsByPath();
            self::assertArrayHasKey('sort', $errorsByPath);
            self::assertArrayHasKey('include', $errorsByPath);
            foreach ($e->errors() as $error) {
                self::assertSame('maxItems', $error->keyword);
            }
        }
    }

    public function testConstructorRejectsInvalidSortAndIncludeCaps(): void
    {
        try {
            new QueryParser(maxSortClauses: 0);
            self::fail('Expected InvalidArgumentException for maxSortClauses: 0.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Max sort clauses', $e->getMessage());
        }

        try {
            new QueryParser(maxIncludes: 0);
            self::fail('Expected InvalidArgumentException for maxIncludes: 0.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Max includes', $e->getMessage());
        }

        try {
            new QueryParser(maxFilterClauses: 0);
            self::fail('Expected InvalidArgumentException for maxFilterClauses: 0.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Max filter clauses', $e->getMessage());
        }
    }

    public function testEnforcesConfigurableFilterClauseCap(): void
    {
        $parser = new QueryParser(defaultLimit: 10, maxLimit: 50, maxSortClauses: 2, maxIncludes: 2, maxFilterClauses: 2);

        // At boundary with 2 scalar filters -> succeeds
        $twoScalars = $parser->parse([
            'filter' => ['state' => 'published', 'slug' => 'hello'],
        ]);
        self::assertSame(['state' => 'published', 'slug' => 'hello'], $twoScalars->filters);

        // At boundary with 1 field containing 2 operator clauses -> succeeds
        $twoOperators = $parser->parse([
            'filter' => ['created_at' => ['gte' => '2026-01-01', 'lte' => '2026-12-31']],
        ]);
        self::assertSame(['created_at' => ['gte' => '2026-01-01', 'lte' => '2026-12-31']], $twoOperators->filters);

        // List value (`in`) counts as 1 clause -> 1 list + 1 scalar = 2 clauses -> succeeds
        $listAndScalar = $parser->parse([
            'filter' => ['tag' => ['php', 'cms', 'api'], 'state' => 'published'],
        ]);
        self::assertSame(['tag' => ['php', 'cms', 'api'], 'state' => 'published'], $listAndScalar->filters);

        // Exceeding cap with top-level filter fields -> ValidationException with maxProperties
        try {
            $parser->parse([
                'filter' => ['a' => '1', 'b' => '2', 'c' => '3'],
            ]);
            self::fail('Expected ValidationException when exceeding filter clause cap.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(1, $errors);
            self::assertSame('filter', $errors[0]->path);
            self::assertSame('maxProperties', $errors[0]->keyword);
            self::assertSame('Query parameter "filter" supports at most 2 filter clauses, got 3.', $errors[0]->message);
        }

        // Exceeding cap via operator clauses -> ValidationException with maxProperties
        try {
            $parser->parse([
                'filter' => [
                    'state' => 'published',
                    'created_at' => ['gte' => '2026-01-01', 'lte' => '2026-12-31'],
                ],
            ]);
            self::fail('Expected ValidationException when operator clauses exceed filter cap.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(1, $errors);
            self::assertSame('filter', $errors[0]->path);
            self::assertSame('maxProperties', $errors[0]->keyword);
            self::assertSame('Query parameter "filter" supports at most 2 filter clauses, got 3.', $errors[0]->message);
        }

        // Default constructor uses DEFAULT_MAX_FILTER_CLAUSES (20): 20 passes, 21 fails
        $defaultParser = new QueryParser();
        $twentyFilters = [];
        for ($i = 1; $i <= QueryParser::DEFAULT_MAX_FILTER_CLAUSES; $i++) {
            $twentyFilters['f' . $i] = (string) $i;
        }
        self::assertCount(20, $defaultParser->parse(['filter' => $twentyFilters])->filters);

        $twentyOneFilters = $twentyFilters;
        $twentyOneFilters['f21'] = '21';
        try {
            $defaultParser->parse(['filter' => $twentyOneFilters]);
            self::fail('Expected ValidationException for 21 filter clauses with default cap.');
        } catch (ValidationException $e) {
            self::assertSame('filter', $e->errors()[0]->path);
            self::assertSame('maxProperties', $e->errors()[0]->keyword);
        }
    }

    public function testMinimumBoundaryConstructorAndWhitespaceAndMultiErrorEdgeCases(): void
    {
        $minParser = new QueryParser(defaultLimit: 1, maxLimit: 1, maxSortClauses: 1, maxIncludes: 1, maxFilterClauses: 1);
        $parsed = $minParser->parse([
            'sort' => '- title',
            'page' => ['limit' => ' 1 ', 'offset' => ' 0 '],
            'include' => ' author ',
            'dry_run' => ' true ',
        ]);
        self::assertSame([['field' => 'title', 'direction' => 'desc']], $parsed->sort);
        self::assertSame(1, $parsed->limit);
        self::assertSame(0, $parsed->offset);
        self::assertSame(['author'], $parsed->include);
        self::assertTrue($parsed->dryRun);
        self::assertFalse($minParser->parse(['dry_run' => ' false '])->dryRun);
        self::assertSame([['field' => 'slug', 'direction' => 'asc']], $minParser->parse(['sort' => '+ slug'])->sort);

        // Whitespace-only filter/fields keys, non-string fields map values, and multi-error collection
        try {
            $minParser->parse([
                'filter' => ['   ' => 'a', '' => 'b'],
                'fields' => ['   ' => 'title', 'article' => ['x']],
            ]);
            self::fail('Expected ValidationException for malformed filter/fields maps.');
        } catch (ValidationException $e) {
            self::assertCount(4, $e->errors());
            $errorsByPath = $e->validationResult()->errorsByPath();
            self::assertCount(2, $errorsByPath['filter'] ?? []);
            self::assertArrayHasKey('fields', $errorsByPath);
            self::assertArrayHasKey('fields.article', $errorsByPath);
        }
    }
}
