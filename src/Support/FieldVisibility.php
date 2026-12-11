<?php

declare(strict_types=1);

namespace PhrameCms\Api\Support;

use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Model\EntityRecord;

/**
 * Shared internal helpers for `apiVisible` field redaction, includeable reference resolution, and sparse fieldsets.
 *
 * @internal
 */
final readonly class FieldVisibility
{
    private const string ENTITY_REFERENCE_FIELD_TYPE = 'entity_reference';

    /**
     * @return array<string, true>
     */
    public static function hiddenFields(
        ?EntitySchemaRegistryInterface $schemaRegistry,
        string $entityType,
        string $bundle,
    ): array {
        if ($schemaRegistry === null) {
            return [];
        }

        $hidden = [];
        foreach ($schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!$instance->apiVisible) {
                $hidden[$instance->fieldName] = true;
            }
        }

        return $hidden;
    }

    /**
     * Resolves visible `entity_reference` field names eligible for `?include=` sideloading.
     *
     * @return ?array<string, true> Null when no schema registry is configured
     */
    public static function includeableReferenceFields(
        ?EntitySchemaRegistryInterface $schemaRegistry,
        string $entityType,
        string $bundle,
    ): ?array {
        if ($schemaRegistry === null) {
            return null;
        }

        $allowed = [];
        foreach ($schemaRegistry->listFieldInstances($entityType, $bundle) as $instance) {
            if (!$instance->apiVisible) {
                continue;
            }

            $storage = $schemaRegistry->getFieldStorage($entityType, $instance->fieldName);
            if ($storage !== null && $storage->type === self::ENTITY_REFERENCE_FIELD_TYPE) {
                $allowed[$instance->fieldName] = true;
            }
        }

        return $allowed;
    }

    /**
     * @return list<string>
     */
    public static function sparseFieldsFor(EntityRecord $entity, ApiQuery $query): array
    {
        $resourceType = sprintf('%s--%s', $entity->entityType, $entity->bundle);

        return $query->sparseFields[$resourceType]
            ?? $query->sparseFields[$entity->bundle]
            ?? [];
    }

    public static function redactDiff(
        mixed $diff,
        ?EntitySchemaRegistryInterface $schemaRegistry,
        string $entityType,
        string $bundle,
    ): mixed {
        if (!is_array($diff)) {
            return $diff;
        }

        $hiddenFields = self::hiddenFields($schemaRegistry, $entityType, $bundle);
        if ($hiddenFields === []) {
            return $diff;
        }

        foreach (['before', 'after'] as $side) {
            $snapshot = $diff[$side] ?? null;
            if (!is_array($snapshot) || !is_array($snapshot['fields'] ?? null)) {
                continue;
            }

            $snapshot['fields'] = array_diff_key($snapshot['fields'], $hiddenFields);
            $diff[$side] = $snapshot;
        }

        return $diff;
    }
}
