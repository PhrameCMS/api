<?php

declare(strict_types=1);

namespace PhrameCms\Api\Contract;

use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityRecord;

interface ResourceSerializerInterface
{
    /**
     * Serializes a single entity record into a JSON:API ResourceObject.
     *
     * @param list<string> $sparseFields
     */
    public function serializeEntity(
        EntityRecord $entity,
        array $sparseFields = [],
        bool $publicView = false,
    ): ResourceObject;

    /**
     * Serializes an EntityPage collection into a JSON:API envelope with pagination links and metadata.
     *
     * @param list<ResourceObject> $included
     */
    public function serializeCollection(
        EntityPage $page,
        string $basePath,
        ApiQuery $query,
        array $included = [],
        bool $publicView = false,
    ): JsonApiDocument;
}
