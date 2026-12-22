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
        self::assertSame([], $query->anyOf);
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
            'any_of' => [
                'params' => ['any_of' => [['title' => 'oak']]],
                'path' => 'any_of',
                'message' => 'Unrecognized query parameter "any_of". Use "filter[any_of][0][...]" instead of "any_of".',
            ],
            'anyOf' => [
                'params' => ['anyOf' => [['title' => 'oak']]],
                'path' => 'anyOf',
                'message' => 'Unrecognized query parameter "anyOf". Use "filter[any_of][0][...]" instead of "anyOf".',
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

        try {
            new QueryParser(maxAnyOfBranches: 0);
            self::fail('Expected InvalidArgumentException for maxAnyOfBranches: 0.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Max any_of branches', $e->getMessage());
        }

        try {
            new QueryParser(maxAnyOfBranches: 11);
            self::fail('Expected InvalidArgumentException for maxAnyOfBranches: 11.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Max any_of branches', $e->getMessage());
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

    public function testParsesBoundedAnyOfFilterGroupsAndEnforcesCapsAndBounds(): void
    {
        $parser = new QueryParser();

        $query = $parser->parse([
            'filter' => [
                'state' => 'published',
                'any_of' => [
                    ['common_name' => ['contains' => 'oak']],
                    ['scientific_name' => ['contains' => 'quercus'], 'tag' => ['tree', 'hardwood']],
                ],
            ],
            'sort' => 'common_name',
            'page' => ['limit' => '10', 'offset' => '5'],
        ]);

        self::assertSame(['state' => 'published'], $query->filters);
        self::assertSame([
            ['common_name' => ['contains' => 'oak']],
            ['scientific_name' => ['contains' => 'quercus'], 'tag' => ['tree', 'hardwood']],
        ], $query->anyOf);
        self::assertSame([['field' => 'common_name', 'direction' => 'asc']], $query->sort);
        self::assertSame(10, $query->limit);
        self::assertSame(5, $query->offset);

        // Default cap boundary: 10 branches succeeds, 11 branches fails with maxItems
        $tenBranches = [];
        for ($i = 0; $i < QueryParser::DEFAULT_MAX_ANY_OF_BRANCHES; $i++) {
            $tenBranches[] = ['title' => 'item_' . $i];
        }
        $atDefaultCap = $parser->parse(['filter' => ['any_of' => $tenBranches]]);
        self::assertCount(10, $atDefaultCap->anyOf);

        $elevenBranches = [...$tenBranches, ['title' => 'overflow']];
        try {
            $parser->parse(['filter' => ['any_of' => $elevenBranches]]);
            self::fail('Expected ValidationException when exceeding 10 any_of branches.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(1, $errors);
            self::assertSame('filter.any_of', $errors[0]->path);
            self::assertSame('maxItems', $errors[0]->keyword);
            self::assertSame('Query parameter "filter[any_of]" supports at most 10 branches, got 11.', $errors[0]->message);
        }

        // Custom tighter cap (maxAnyOfBranches: 2)
        $tightParser = new QueryParser(maxFilterClauses: 3, maxAnyOfBranches: 2);
        $twoBranches = $tightParser->parse([
            'filter' => [
                'state' => 'published',
                'any_of' => [
                    ['common_name' => ['contains' => 'oak']],
                    ['scientific_name' => ['contains' => 'oak']],
                ],
            ],
        ]);
        self::assertCount(2, $twoBranches->anyOf);

        // 3 branches exceeds maxAnyOfBranches: 2
        try {
            $tightParser->parse([
                'filter' => [
                    'any_of' => [
                        ['a' => '1'],
                        ['b' => '2'],
                        ['c' => '3'],
                    ],
                ],
            ]);
            self::fail('Expected ValidationException when exceeding custom maxAnyOfBranches.');
        } catch (ValidationException $e) {
            self::assertSame('filter.any_of', $e->errors()[0]->path);
            self::assertSame('maxItems', $e->errors()[0]->keyword);
        }

        // Clauses inside any_of branches count toward maxFilterClauses (1 top-level + 3 inside any_of = 4 > 3)
        try {
            $tightParser->parse([
                'filter' => [
                    'state' => 'published',
                    'any_of' => [
                        ['created_at' => ['gte' => '2026-01-01', 'lte' => '2026-12-31']],
                        ['title' => ['contains' => 'oak']],
                    ],
                ],
            ]);
            self::fail('Expected ValidationException when total filter + any_of clauses exceed maxFilterClauses.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(1, $errors);
            self::assertSame('filter', $errors[0]->path);
            self::assertSame('maxProperties', $errors[0]->keyword);
            self::assertSame('Query parameter "filter" supports at most 3 filter clauses, got 4.', $errors[0]->message);
        }

        // Minimum valid constructor boundary maxAnyOfBranches: 1
        $singleBranchParser = new QueryParser(maxAnyOfBranches: 1);
        self::assertCount(1, $singleBranchParser->parse(['filter' => ['any_of' => [['title' => 'oak']]]])->anyOf);
    }

    public function testRejectsMalformedAndNestedAnyOfFilterGroups(): void
    {
        $parser = new QueryParser();

        // filter[anyOf] camelCase hint (continues parsing remaining filter keys)
        try {
            $parser->parse(['filter' => ['anyOf' => [['title' => 'oak']], '' => 'bad']]);
            self::fail('Expected ValidationException for filter[anyOf].');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(2, $errors);
            self::assertSame('filter.anyOf', $errors[0]->path);
            self::assertSame('additionalProperties', $errors[0]->keyword);
            self::assertSame('Unrecognized filter key "anyOf". Use "filter[any_of][0][...]" instead of "filter[anyOf]".', $errors[0]->message);
            self::assertSame('filter', $errors[1]->path);
            self::assertSame('key', $errors[1]->keyword);
        }

        // Non-list / scalar / associative / sparse any_of values -> type error on filter.any_of
        foreach ([
            'scalar' => 'oak',
            'assoc_map' => ['title' => ['contains' => 'oak']],
            'sparse_numeric' => [0 => ['title' => 'oak'], 2 => ['slug' => 'oak']],
            'one_indexed' => [1 => ['title' => 'oak']],
        ] as $label => $invalidAnyOf) {
            try {
                $parser->parse(['filter' => ['any_of' => $invalidAnyOf]]);
                self::fail(sprintf('Expected ValidationException for case "%s".', $label));
            } catch (ValidationException $e) {
                $errors = $e->errors();
                self::assertCount(1, $errors, $label);
                self::assertSame('filter.any_of', $errors[0]->path, $label);
                self::assertSame('type', $errors[0]->keyword, $label);
            }
        }

        // Empty any_of list -> minItems
        try {
            $parser->parse(['filter' => ['any_of' => []]]);
            self::fail('Expected ValidationException for empty any_of.');
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(1, $errors);
            self::assertSame('filter.any_of', $errors[0]->path);
            self::assertSame('minItems', $errors[0]->keyword);
        }

        // Malformed branches, whitespace keys, and nested any_of/anyOf all collected cleanly
        try {
            $parser->parse([
                'filter' => [
                    'any_of' => [
                        'not-a-map',
                        [],
                        ['list', 'branch'],
                        ['   ' => 'oak', '' => 'pine', 0 => 'int-key'],
                        ['any_of' => [['title' => 'oak']]],
                        ['anyOf' => [['title' => 'pine']]],
                    ],
                ],
            ]);
            self::fail('Expected ValidationException for invalid any_of branches.');
        } catch (ValidationException $e) {
            self::assertCount(8, $e->errors());
            self::assertSame('filter.any_of.0', $e->errors()[0]->path);
            self::assertSame('type', $e->errors()[0]->keyword);
            self::assertSame('filter.any_of.1', $e->errors()[1]->path);
            self::assertSame('minProperties', $e->errors()[1]->keyword);
            self::assertSame('filter.any_of.2', $e->errors()[2]->path);
            self::assertSame('type', $e->errors()[2]->keyword);
            self::assertSame('filter.any_of.3', $e->errors()[3]->path);
            self::assertSame('key', $e->errors()[3]->keyword);
            self::assertSame('filter.any_of.3', $e->errors()[4]->path);
            self::assertSame('key', $e->errors()[4]->keyword);
            self::assertSame('filter.any_of.3', $e->errors()[5]->path);
            self::assertSame('key', $e->errors()[5]->keyword);
            self::assertSame('filter.any_of.4.any_of', $e->errors()[6]->path);
            self::assertSame('additionalProperties', $e->errors()[6]->keyword);
            self::assertSame('filter.any_of.5.anyOf', $e->errors()[7]->path);
            self::assertSame('additionalProperties', $e->errors()[7]->keyword);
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
