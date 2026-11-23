<?php

declare(strict_types=1);

namespace PhrameCms\Api\Document;

use InvalidArgumentException;
use JsonSerializable;

final readonly class ResourceObject implements JsonSerializable
{
    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     * @param array<string, mixed> $meta
     *
     * @throws InvalidArgumentException When the JSON:API resource type is empty
     */
    public function __construct(
        public string $type,
        public string $id,
        public array $attributes = [],
        public array $relationships = [],
        public array $meta = [],
    ) {
        if (trim($type) === '') {
            throw new InvalidArgumentException('ResourceObject type must not be empty.');
        }
    }

    /**
     * @return array{
     *     type: string,
     *     id: string,
     *     attributes?: array<string, mixed>,
     *     relationships?: array<string, mixed>,
     *     meta?: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        $payload = [
            'type' => $this->type,
            'id' => $this->id,
        ];

        if ($this->attributes !== []) {
            $payload['attributes'] = $this->attributes;
        }

        if ($this->relationships !== []) {
            $payload['relationships'] = $this->relationships;
        }

        if ($this->meta !== []) {
            $payload['meta'] = $this->meta;
        }

        return $payload;
    }

    /**
     * @return array{
     *     type: string,
     *     id: string,
     *     attributes?: array<string, mixed>,
     *     relationships?: array<string, mixed>,
     *     meta?: array<string, mixed>,
     * }
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
