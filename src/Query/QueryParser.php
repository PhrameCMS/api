<?php

declare(strict_types=1);

namespace PhrameCms\Api\Query;

use InvalidArgumentException;
use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Model\EntityQuery;

final readonly class QueryParser implements QueryParserInterface
{
    public const int DEFAULT_LIMIT = 50;
    public const int DEFAULT_MAX_LIMIT = 100;
    public const int DEFAULT_MAX_SORT_CLAUSES = 10;
    public const int DEFAULT_MAX_INCLUDES = 10;
    public const int DEFAULT_MAX_FILTER_CLAUSES = 20;
    public const int DEFAULT_MAX_ANY_OF_BRANCHES = EntityQuery::MAX_ANY_OF_BRANCHES;

    /** @var list<string> */
    private const array ALLOWED_TOP_LEVEL_PARAMS = [
        'filter',
        'sort',
        'page',
        'fields',
        'include',
        'dry_run',
    ];

    /** @var list<string> */
    private const array ALLOWED_PAGE_PARAMS = [
        'limit',
        'offset',
    ];

    /** @var array<string, string> */
    private const array TOP_LEVEL_PARAM_HINTS = [
        'limit' => 'Use "page[limit]" instead of "limit".',
        'offset' => 'Use "page[offset]" instead of "offset".',
        'filters' => 'Use "filter[...]" instead of "filters".',
        'any_of' => 'Use "filter[any_of][0][...]" instead of "any_of".',
        'anyOf' => 'Use "filter[any_of][0][...]" instead of "anyOf".',
    ];

    public function __construct(
        private int $defaultLimit = self::DEFAULT_LIMIT,
        private int $maxLimit = self::DEFAULT_MAX_LIMIT,
        private int $maxSortClauses = self::DEFAULT_MAX_SORT_CLAUSES,
        private int $maxIncludes = self::DEFAULT_MAX_INCLUDES,
        private int $maxFilterClauses = self::DEFAULT_MAX_FILTER_CLAUSES,
        private int $maxAnyOfBranches = self::DEFAULT_MAX_ANY_OF_BRANCHES,
    ) {
        if ($defaultLimit < 1) {
            throw new InvalidArgumentException(sprintf('Default limit must be at least 1, got %d.', $defaultLimit));
        }

        if ($maxLimit < $defaultLimit) {
            throw new InvalidArgumentException(sprintf(
                'Max limit (%d) must be greater than or equal to default limit (%d).',
                $maxLimit,
                $defaultLimit,
            ));
        }

        if ($maxSortClauses < 1) {
            throw new InvalidArgumentException(sprintf('Max sort clauses must be at least 1, got %d.', $maxSortClauses));
        }

        if ($maxIncludes < 1) {
            throw new InvalidArgumentException(sprintf('Max includes must be at least 1, got %d.', $maxIncludes));
        }

        if ($maxFilterClauses < 1) {
            throw new InvalidArgumentException(sprintf('Max filter clauses must be at least 1, got %d.', $maxFilterClauses));
        }

        if ($maxAnyOfBranches < 1 || $maxAnyOfBranches > EntityQuery::MAX_ANY_OF_BRANCHES) {
            throw new InvalidArgumentException(sprintf(
                'Max any_of branches must be between 1 and %d, got %d.',
                EntityQuery::MAX_ANY_OF_BRANCHES,
                $maxAnyOfBranches,
            ));
        }
    }

    public function parse(array $queryParams): ApiQuery
    {
        /** @var list<ValidationError> $errors */
        $errors = [];

        $this->validateTopLevelParams($queryParams, $errors);
        [$filters, $anyOf] = $this->parseFilters($queryParams, $errors);
        $sort = $this->parseSort($queryParams, $errors);
        [$limit, $offset] = $this->parsePagination($queryParams, $errors);
        $sparseFields = $this->parseSparseFields($queryParams, $errors);
        $include = $this->parseInclude($queryParams, $errors);
        $dryRun = $this->parseDryRun($queryParams, $errors);

        if ($errors !== []) {
            throw ValidationException::fromResult(ValidationResult::invalid($errors));
        }

        return new ApiQuery(
            filters: $filters,
            sort: $sort,
            limit: $limit,
            offset: $offset,
            sparseFields: $sparseFields,
            include: $include,
            dryRun: $dryRun,
            anyOf: $anyOf,
        );
    }

    /**
     * @param array<array-key, mixed> $queryParams
     * @param list<ValidationError> $errors
     */
    private function validateTopLevelParams(array $queryParams, array &$errors): void
    {
        foreach (array_keys($queryParams) as $param) {
            $paramName = (string) $param;
            if (in_array($paramName, self::ALLOWED_TOP_LEVEL_PARAMS, true)) {
                continue;
            }

            $hint = self::TOP_LEVEL_PARAM_HINTS[$paramName]
                ?? sprintf('Supported query parameters: %s.', implode(', ', self::ALLOWED_TOP_LEVEL_PARAMS));

            $errors[] = new ValidationError(
                $paramName,
                sprintf('Unrecognized query parameter "%s". %s', $paramName, $hint),
                'additionalProperties',
            );
        }
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param list<ValidationError> $errors
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private function parseFilters(array $queryParams, array &$errors): array
    {
        if (!array_key_exists('filter', $queryParams)) {
            return [[], []];
        }

        $rawFilter = $queryParams['filter'];
        if (!is_array($rawFilter)) {
            $errors[] = new ValidationError('filter', 'Query parameter "filter" must be an associative map.', 'type');

            return [[], []];
        }

        $clauseCount = 0;
        $filters = [];
        /** @var list<array<string, mixed>> $anyOf */
        $anyOf = [];

        foreach ($rawFilter as $field => $value) {
            if (!is_string($field) || trim($field) === '') {
                $errors[] = new ValidationError('filter', 'Filter field names must be non-empty strings.', 'key');
                continue;
            }

            if ($field === 'any_of') {
                $anyOf = $this->parseAnyOf($value, $errors, $clauseCount);
                continue;
            }

            if ($field === 'anyOf') {
                $errors[] = new ValidationError(
                    'filter.anyOf',
                    'Unrecognized filter key "anyOf". Use "filter[any_of][0][...]" instead of "filter[anyOf]".',
                    'additionalProperties',
                );
                continue;
            }

            $clauseCount += self::countFilterClauses($value);
            $filters[$field] = $value;
        }

        if ($clauseCount > $this->maxFilterClauses) {
            $errors[] = new ValidationError(
                'filter',
                sprintf('Query parameter "filter" supports at most %d filter clauses, got %d.', $this->maxFilterClauses, $clauseCount),
                'maxProperties',
            );

            return [[], []];
        }

        return [$filters, $anyOf];
    }

    /**
     * @param list<ValidationError> $errors
     *
     * @return list<array<string, mixed>>
     */
    private function parseAnyOf(mixed $rawAnyOf, array &$errors, int &$clauseCount): array
    {
        if (!is_array($rawAnyOf) || !array_is_list($rawAnyOf)) {
            $errors[] = new ValidationError(
                'filter.any_of',
                'Query parameter "filter[any_of]" must be a 0-indexed list of filter maps (e.g. "filter[any_of][0][field]=value").',
                'type',
            );

            return [];
        }

        if ($rawAnyOf === []) {
            $errors[] = new ValidationError(
                'filter.any_of',
                'Query parameter "filter[any_of]" must contain at least 1 branch.',
                'minItems',
            );

            return [];
        }

        if (count($rawAnyOf) > $this->maxAnyOfBranches) {
            $errors[] = new ValidationError(
                'filter.any_of',
                sprintf(
                    'Query parameter "filter[any_of]" supports at most %d branches, got %d.',
                    $this->maxAnyOfBranches,
                    count($rawAnyOf),
                ),
                'maxItems',
            );

            return [];
        }

        /** @var list<array<string, mixed>> $branches */
        $branches = [];

        foreach ($rawAnyOf as $index => $rawBranch) {
            if (!is_array($rawBranch) || $rawBranch === [] || array_is_list($rawBranch)) {
                $errors[] = new ValidationError(
                    sprintf('filter.any_of.%d', $index),
                    sprintf('Query parameter "filter[any_of][%d]" must be a non-empty filter map.', $index),
                    $rawBranch === [] ? 'minProperties' : 'type',
                );
                continue;
            }

            /** @var array<string, mixed> $branch */
            $branch = [];
            foreach ($rawBranch as $field => $value) {
                if (!is_string($field) || trim($field) === '') {
                    $errors[] = new ValidationError(
                        sprintf('filter.any_of.%d', $index),
                        sprintf('Filter field names in "filter[any_of][%d]" must be non-empty strings.', $index),
                        'key',
                    );
                    continue;
                }

                if ($field === 'any_of' || $field === 'anyOf') {
                    $errors[] = new ValidationError(
                        sprintf('filter.any_of.%d.%s', $index, $field),
                        sprintf('Nested "%s" groups are not allowed inside "filter[any_of][%d]".', $field, $index),
                        'additionalProperties',
                    );
                    continue;
                }

                $clauseCount += self::countFilterClauses($value);
                $branch[$field] = $value;
            }

            $branches[] = $branch;
        }

        return $branches;
    }

    private static function countFilterClauses(mixed $value): int
    {
        return is_array($value) && !array_is_list($value) ? count($value) : 1;
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param list<ValidationError> $errors
     *
     * @return list<array{field: string, direction: 'asc'|'desc'}>
     */
    private function parseSort(array $queryParams, array &$errors): array
    {
        if (!array_key_exists('sort', $queryParams)) {
            return [];
        }

        $rawSort = $queryParams['sort'];
        if (!is_string($rawSort)) {
            $errors[] = new ValidationError('sort', 'Query parameter "sort" must be a comma-separated string.', 'type');

            return [];
        }

        if (trim($rawSort) === '') {
            $errors[] = new ValidationError('sort', 'Query parameter "sort" must not be empty.', 'minLength');

            return [];
        }

        $clauses = [];
        foreach (explode(',', $rawSort) as $segment) {
            $token = trim($segment);
            if ($token === '') {
                $errors[] = new ValidationError('sort', 'Query parameter "sort" must not contain empty field names.', 'format');

                return [];
            }

            if (str_starts_with($token, '-')) {
                $direction = 'desc';
                $field = trim(substr($token, 1));
            } elseif (str_starts_with($token, '+')) {
                $direction = 'asc';
                $field = trim(substr($token, 1));
            } else {
                $direction = 'asc';
                $field = $token;
            }

            if ($field === '') {
                $errors[] = new ValidationError('sort', 'Sort field name must not be empty.', 'format');

                return [];
            }

            $clauses[] = [
                'field' => $field,
                'direction' => $direction,
            ];
        }

        if (count($clauses) > $this->maxSortClauses) {
            $errors[] = new ValidationError(
                'sort',
                sprintf('Query parameter "sort" supports at most %d sort clauses, got %d.', $this->maxSortClauses, count($clauses)),
                'maxItems',
            );

            return [];
        }

        return $clauses;
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param list<ValidationError> $errors
     *
     * @return array{0: int, 1: int}
     */
    private function parsePagination(array $queryParams, array &$errors): array
    {
        $limit = $this->defaultLimit;
        $offset = 0;

        if (!array_key_exists('page', $queryParams)) {
            return [$limit, $offset];
        }

        $rawPage = $queryParams['page'];
        if (!is_array($rawPage)) {
            $errors[] = new ValidationError('page', 'Query parameter "page" must be an associative map.', 'type');

            return [$limit, $offset];
        }

        foreach (array_keys($rawPage) as $subKey) {
            $subKeyName = (string) $subKey;
            if (in_array($subKeyName, self::ALLOWED_PAGE_PARAMS, true)) {
                continue;
            }

            $errors[] = new ValidationError(
                sprintf('page.%s', $subKeyName),
                sprintf(
                    'Unrecognized pagination parameter "page[%s]". Supported pagination parameters: "page[limit]" and "page[offset]".',
                    $subKeyName,
                ),
                'additionalProperties',
            );
        }

        if (array_key_exists('limit', $rawPage)) {
            $parsedLimit = self::parseInteger($rawPage['limit']);
            if ($parsedLimit === null) {
                $errors[] = new ValidationError('page.limit', 'Query parameter "page[limit]" must be an integer.', 'type');
            } elseif ($parsedLimit < 1 || $parsedLimit > $this->maxLimit) {
                $errors[] = new ValidationError(
                    'page.limit',
                    sprintf('Query parameter "page[limit]" must be between 1 and %d, got %d.', $this->maxLimit, $parsedLimit),
                    'range',
                );
            } else {
                $limit = $parsedLimit;
            }
        }

        if (array_key_exists('offset', $rawPage)) {
            $parsedOffset = self::parseInteger($rawPage['offset']);
            if ($parsedOffset === null) {
                $errors[] = new ValidationError('page.offset', 'Query parameter "page[offset]" must be an integer.', 'type');
            } elseif ($parsedOffset < 0) {
                $errors[] = new ValidationError(
                    'page.offset',
                    sprintf('Query parameter "page[offset]" must be non-negative, got %d.', $parsedOffset),
                    'minimum',
                );
            } else {
                $offset = $parsedOffset;
            }
        }

        return [$limit, $offset];
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param list<ValidationError> $errors
     *
     * @return array<string, list<string>>
     */
    private function parseSparseFields(array $queryParams, array &$errors): array
    {
        if (!array_key_exists('fields', $queryParams)) {
            return [];
        }

        $rawFields = $queryParams['fields'];
        if (!is_array($rawFields)) {
            $errors[] = new ValidationError('fields', 'Query parameter "fields" must be an associative map.', 'type');

            return [];
        }

        $sparseFields = [];
        foreach ($rawFields as $resourceType => $fieldSpec) {
            if (!is_string($resourceType) || trim($resourceType) === '') {
                $errors[] = new ValidationError('fields', 'Sparse fieldset resource types must be non-empty strings.', 'key');
                continue;
            }

            if (!is_string($fieldSpec) || trim($fieldSpec) === '') {
                $errors[] = new ValidationError(
                    sprintf('fields.%s', $resourceType),
                    sprintf('Query parameter "fields[%s]" must be a non-empty comma-separated string.', $resourceType),
                    'type',
                );
                continue;
            }

            $parsed = [];
            $seen = [];
            $valid = true;

            foreach (explode(',', $fieldSpec) as $segment) {
                $field = trim($segment);
                if ($field === '') {
                    $errors[] = new ValidationError(
                        sprintf('fields.%s', $resourceType),
                        sprintf('Query parameter "fields[%s]" must not contain empty field names.', $resourceType),
                        'format',
                    );
                    $valid = false;
                    break;
                }

                if (!isset($seen[$field])) {
                    $seen[$field] = true;
                    $parsed[] = $field;
                }
            }

            if ($valid) {
                $sparseFields[$resourceType] = $parsed;
            }
        }

        return $sparseFields;
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param list<ValidationError> $errors
     *
     * @return list<string>
     */
    private function parseInclude(array $queryParams, array &$errors): array
    {
        if (!array_key_exists('include', $queryParams)) {
            return [];
        }

        $rawInclude = $queryParams['include'];
        if (!is_string($rawInclude)) {
            $errors[] = new ValidationError('include', 'Query parameter "include" must be a comma-separated string.', 'type');

            return [];
        }

        if (trim($rawInclude) === '') {
            $errors[] = new ValidationError('include', 'Query parameter "include" must not be empty.', 'minLength');

            return [];
        }

        $include = [];
        $seen = [];
        foreach (explode(',', $rawInclude) as $segment) {
            $relation = trim($segment);
            if ($relation === '') {
                $errors[] = new ValidationError('include', 'Query parameter "include" must not contain empty relationship names.', 'format');

                return [];
            }

            if (!isset($seen[$relation])) {
                $seen[$relation] = true;
                $include[] = $relation;
            }
        }

        if (count($include) > $this->maxIncludes) {
            $errors[] = new ValidationError(
                'include',
                sprintf('Query parameter "include" supports at most %d relationships, got %d.', $this->maxIncludes, count($include)),
                'maxItems',
            );

            return [];
        }

        return $include;
    }

    /**
     * @param array<string, mixed> $queryParams
     * @param list<ValidationError> $errors
     */
    private function parseDryRun(array $queryParams, array &$errors): bool
    {
        if (!array_key_exists('dry_run', $queryParams)) {
            return false;
        }

        $raw = $queryParams['dry_run'];
        if (is_bool($raw)) {
            return $raw;
        }

        if ($raw === 1 || $raw === 0) {
            return $raw === 1;
        }

        if (is_string($raw)) {
            $normalized = strtolower(trim($raw));
            if ($normalized === 'true' || $normalized === '1') {
                return true;
            }

            if ($normalized === 'false' || $normalized === '0') {
                return false;
            }
        }

        $errors[] = new ValidationError('dry_run', 'Query parameter "dry_run" must be a boolean ("true" or "false").', 'type');

        return false;
    }

    private static function parseInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if (preg_match('/\A-?\d+\z/', $trimmed) !== 1) {
            return null;
        }

        $filtered = filter_var($trimmed, FILTER_VALIDATE_INT);

        return is_int($filtered) ? $filtered : null;
    }
}
