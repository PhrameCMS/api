<?php

declare(strict_types=1);

namespace PhrameCms\Api\Serializer;

use DateTimeInterface;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityRecord;

final readonly class ResourceSerializer implements ResourceSerializerInterface
{
    public function __construct(
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
    ) {}

    public function serializeEntity(
        EntityRecord $entity,
        array $sparseFields = [],
        bool $publicView = false,
    ): ResourceObject {
        $hiddenFields = $this->resolveHiddenFields($entity->entityType, $entity->bundle);

        return $this->serializeEntityWithHiddenFields($entity, $sparseFields, $publicView, $hiddenFields);
    }

    public function serializeCollection(
        EntityPage $page,
        string $basePath,
        ApiQuery $query,
        array $included = [],
        bool $publicView = false,
    ): JsonApiDocument {
        $items = [];
        /** @var array<string, array<string, true>> $hiddenFieldsCache */
        $hiddenFieldsCache = [];

        foreach ($page->items as $entity) {
            $bundleKey = $entity->entityType . '.' . $entity->bundle;
            if (!array_key_exists($bundleKey, $hiddenFieldsCache)) {
                $hiddenFieldsCache[$bundleKey] = $this->resolveHiddenFields($entity->entityType, $entity->bundle);
            }

            $sparseFields = $this->resolveSparseFields($entity, $query);
            $items[] = $this->serializeEntityWithHiddenFields(
                $entity,
                $sparseFields,
                $publicView,
                $hiddenFieldsCache[$bundleKey],
            );
        }

        $lastOffset = $page->total > 0
            ? (int) (floor(($page->total - 1) / $page->limit) * $page->limit)
            : 0;

        $links = [
            'self' => $this->buildPageLink($basePath, $query, $page->limit, $page->offset),
            'first' => $this->buildPageLink($basePath, $query, $page->limit, 0),
        ];

        if ($page->offset > 0) {
            $links['prev'] = $this->buildPageLink($basePath, $query, $page->limit, max(0, $page->offset - $page->limit));
        }

        if ($page->offset + $page->limit < $page->total) {
            $links['next'] = $this->buildPageLink($basePath, $query, $page->limit, $page->offset + $page->limit);
        }

        $links['last'] = $this->buildPageLink($basePath, $query, $page->limit, $lastOffset);

        return new JsonApiDocument(
            data: $items,
            included: $included,
            meta: [
                'total' => $page->total,
                'limit' => $page->limit,
                'offset' => $page->offset,
            ],
            links: $links,
        );
    }

    /**
     * @param list<string> $sparseFields
     * @param array<string, true> $hiddenFields
     */
    private function serializeEntityWithHiddenFields(
        EntityRecord $entity,
        array $sparseFields,
        bool $publicView,
        array $hiddenFields,
    ): ResourceObject {
        $fields = $hiddenFields !== []
            ? array_diff_key($entity->fields, $hiddenFields)
            : $entity->fields;

        $systemAttributes = [
            'state' => $entity->state->value,
            'createdAt' => $entity->createdAt->format(DateTimeInterface::ATOM),
            'updatedAt' => $entity->updatedAt->format(DateTimeInterface::ATOM),
        ];

        if (!$publicView) {
            $systemAttributes['createdBy'] = $entity->createdBy;
            $systemAttributes['updatedBy'] = $entity->updatedBy;
        }

        $attributes = array_merge($fields, $systemAttributes);

        if ($sparseFields !== []) {
            $attributes = array_intersect_key($attributes, array_flip($sparseFields));
        }

        return new ResourceObject(
            type: sprintf('%s--%s', $entity->entityType, $entity->bundle),
            id: $entity->id,
            attributes: $attributes,
            meta: [
                'revisionId' => $entity->revisionId,
                'displayLabel' => $entity->displayLabel(),
            ],
        );
    }

    /**
     * @return array<string, true>
     */
    private function resolveHiddenFields(string $entityType, string $bundle): array
    {
        if ($this->schemaRegistry === null) {
            return [];
        }

        $hidden = [];
        foreach ($this->schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!$instance->apiVisible) {
                $hidden[$instance->fieldName] = true;
            }
        }

        return $hidden;
    }

    /**
     * @return list<string>
     */
    private function resolveSparseFields(EntityRecord $entity, ApiQuery $query): array
    {
        $resourceType = sprintf('%s--%s', $entity->entityType, $entity->bundle);

        return $query->sparseFields[$resourceType]
            ?? $query->sparseFields[$entity->bundle]
            ?? [];
    }

    private function buildPageLink(string $basePath, ApiQuery $query, int $limit, int $offset): string
    {
        $params = [];

        if ($query->filters !== []) {
            $params['filter'] = $query->filters;
        }

        if ($query->sort !== []) {
            $params['sort'] = implode(',', array_map(
                static fn(array $clause): string => ($clause['direction'] === 'desc' ? '-' : '') . $clause['field'],
                $query->sort,
            ));
        }

        if ($query->sparseFields !== []) {
            $fieldsParam = [];
            foreach ($query->sparseFields as $type => $fields) {
                $fieldsParam[$type] = implode(',', $fields);
            }
            $params['fields'] = $fieldsParam;
        }

        if ($query->include !== []) {
            $params['include'] = implode(',', $query->include);
        }

        $params['page'] = [
            'limit' => $limit,
            'offset' => $offset,
        ];

        return $basePath . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
