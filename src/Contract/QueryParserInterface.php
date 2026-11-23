<?php

declare(strict_types=1);

namespace PhrameCms\Api\Contract;

use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Core\Exception\ValidationException;

interface QueryParserInterface
{
    /**
     * Parses raw HTTP query parameters into a validated ApiQuery DTO.
     *
     * @param array<string, mixed> $queryParams
     *
     * @throws ValidationException On malformed query params or out-of-bounds page limits
     */
    public function parse(array $queryParams): ApiQuery;
}
