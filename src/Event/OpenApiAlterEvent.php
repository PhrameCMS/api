<?php

declare(strict_types=1);

namespace PhrameCms\Api\Event;

use PhrameCms\Core\Event\AlterEvent;

final class OpenApiAlterEvent extends AlterEvent
{
    /**
     * @param array<string, mixed> $spec OpenAPI 3.1.0 specification array
     */
    public function __construct(
        public array $spec = [],
    ) {}
}
