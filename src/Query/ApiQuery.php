<?php

declare(strict_types=1);

namespace PhrameCms\Api\Query;

use JsonSerializable;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Model\EntityQuery;

final readonly class ApiQuery implements JsonSerializable
{
    /**
     * @param array<string, mixed> $filters
     * @param list<array{field: string, direction: 'asc'|'desc'}> $sort
     * @param array<string, list<string>> $sparseFields
     * @param list<string> $include
     * @param list<array<string, mixed>> $anyOf
     *
     * @throws ValidationException
     */
    public function __construct(
        public array $filters = [],
        public array $sort = [],
        public int $limit = 50,
        public int $offset = 0,
        public array $sparseFields = [],
        public array $include = [],
        public bool $dryRun = false,
        public array $anyOf = [],
    ) {
        $errors = [];

        if ($limit < 1) {
            $errors[] = new ValidationError('page.limit', sprintf('Query limit must be at least 1, got %d.', $limit));
        }

        if ($offset < 0) {
            $errors[] = new ValidationError('page.offset', sprintf('Query offset must be non-negative, got %d.', $offset));
        }

        foreach ($sort as $index => $clause) {
            if (trim($clause['field']) === '') {
                $errors[] = new ValidationError(
                    sprintf('sort.%d.field', $index),
                    sprintf('Sort clause at index %d must specify a non-empty field.', $index),
                );
            }
        }

        if (count($anyOf) > EntityQuery::MAX_ANY_OF_BRANCHES) {
            $errors[] = new ValidationError(
                'filter.any_of',
                sprintf(
                    'Query parameter "filter[any_of]" supports at most %d branches, got %d.',
                    EntityQuery::MAX_ANY_OF_BRANCHES,
                    count($anyOf),
                ),
                'maxItems',
            );
        }

        foreach ($anyOf as $index => $branch) {
            if ($branch === []) {
                $errors[] = new ValidationError(
                    sprintf('filter.any_of.%d', $index),
                    sprintf('Query parameter "filter[any_of][%d]" must be a non-empty filter map.', $index),
                    'minProperties',
                );
                continue;
            }

            if (array_is_list($branch)) {
                $errors[] = new ValidationError(
                    sprintf('filter.any_of.%d', $index),
                    sprintf('Query parameter "filter[any_of][%d]" must be a non-empty filter map.', $index),
                    'type',
                );
                continue;
            }

            foreach (array_keys($branch) as $field) {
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
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::fromResult(ValidationResult::invalid($errors));
        }
    }

    /**
     * @return array{
     *     filters: array<string, mixed>,
     *     any_of: list<array<string, mixed>>,
     *     sort: list<array{field: string, direction: 'asc'|'desc'}>,
     *     limit: int,
     *     offset: int,
     *     sparse_fields: array<string, list<string>>,
     *     include: list<string>,
     *     dry_run: bool,
     * }
     */
    public function toArray(): array
    {
        return [
            'filters' => $this->filters,
            'any_of' => $this->anyOf,
            'sort' => $this->sort,
            'limit' => $this->limit,
            'offset' => $this->offset,
            'sparse_fields' => $this->sparseFields,
            'include' => $this->include,
            'dry_run' => $this->dryRun,
        ];
    }

    /**
     * @return array{
     *     filters: array<string, mixed>,
     *     any_of: list<array<string, mixed>>,
     *     sort: list<array{field: string, direction: 'asc'|'desc'}>,
     *     limit: int,
     *     offset: int,
     *     sparse_fields: array<string, list<string>>,
     *     include: list<string>,
     *     dry_run: bool,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
