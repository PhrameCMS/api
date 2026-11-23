<?php

declare(strict_types=1);

namespace PhrameCms\Api\Contract;

interface OpenApiGeneratorInterface
{
    /**
     * Generates the live OpenAPI 3.1.0 specification array.
     *
     * @return array<string, mixed>
     */
    public function generate(): array;
}
