<?php

declare(strict_types=1);

namespace PhrameCms\Api\Document;

use JsonSerializable;

final readonly class JsonApiDocument implements JsonSerializable
{
    /**
     * @param ResourceObject|list<ResourceObject>|null $data
     * @param list<ResourceObject> $included
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $links
     */
    public function __construct(
        public ResourceObject|array|null $data,
        public array $included = [],
        public array $meta = [],
        public array $links = [],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        if ($this->data instanceof ResourceObject) {
            $serializedData = $this->data->toArray();
        } elseif (is_array($this->data)) {
            $serializedData = array_map(
                static fn(ResourceObject $resource): array => $resource->toArray(),
                $this->data,
            );
        } else {
            $serializedData = null;
        }

        $payload = [
            'data' => $serializedData,
        ];

        if ($this->included !== []) {
            $payload['included'] = array_map(
                static fn(ResourceObject $resource): array => $resource->toArray(),
                $this->included,
            );
        }

        if ($this->meta !== []) {
            $payload['meta'] = $this->meta;
        }

        if ($this->links !== []) {
            $payload['links'] = $this->links;
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
