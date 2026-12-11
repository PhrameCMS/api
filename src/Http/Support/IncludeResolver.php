<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http\Support;

use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Api\Support\FieldVisibility;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityRecord;

/**
 * Internal resolver for JSON:API `?include=` relationship sideloading with per-request bounds.
 *
 * @internal
 */
final readonly class IncludeResolver
{
    private const int MAX_ENTITY_ID_LENGTH = 64;

    public function __construct(
        private OperationBus $operationBus,
        private ResourceSerializerInterface $serializer,
        private ?EntitySchemaRegistryInterface $schemaRegistry,
        private int $maxResolvedIncludes,
    ) {}

    /**
     * @param list<EntityRecord> $records
     *
     * @return array{0: array<string, array<string, mixed>>, 1: list<ResourceObject>}
     */
    public function resolve(
        array $records,
        ApiQuery $query,
        ExecutionContext $context,
        bool $publicView = false,
    ): array {
        if ($query->include === [] || $records === []) {
            return [[], []];
        }

        $readContext = new ExecutionContext(
            actor: $context->actor,
            correlationId: $context->correlationId,
            dryRun: false,
            idempotencyKey: null,
        );

        /** @var array<string, ?EntityRecord> $cache */
        $cache = [];
        /** @var array<string, ?array<string, true>> $includeableFieldsCache */
        $includeableFieldsCache = [];
        /** @var array<string, ResourceObject> $includedByKey */
        $includedByKey = [];
        /** @var array<string, array<string, mixed>> $relationshipsById */
        $relationshipsById = [];

        foreach ($records as $record) {
            $bundleKey = $record->entityType . '.' . $record->bundle;
            if (!array_key_exists($bundleKey, $includeableFieldsCache)) {
                $includeableFieldsCache[$bundleKey] = FieldVisibility::includeableReferenceFields(
                    $this->schemaRegistry,
                    $record->entityType,
                    $record->bundle,
                );
            }
            $includeableFields = $includeableFieldsCache[$bundleKey];

            $recordRelationships = [];

            foreach ($query->include as $relationName) {
                if (!array_key_exists($relationName, $record->fields)) {
                    continue;
                }

                if ($includeableFields !== null && !isset($includeableFields[$relationName])) {
                    continue;
                }

                $fieldValue = $record->fields[$relationName];

                if (is_string($fieldValue) && trim($fieldValue) !== '') {
                    $referenced = $this->fetchIncludedRecord($fieldValue, $readContext, $cache, $publicView);
                    if ($referenced === null) {
                        continue;
                    }

                    $refType = sprintf('%s--%s', $referenced->entityType, $referenced->bundle);
                    $recordRelationships[$relationName] = [
                        'data' => [
                            'type' => $refType,
                            'id' => $referenced->id,
                        ],
                    ];

                    $this->registerIncludedResource($referenced, $refType, $query, $publicView, $includedByKey);
                    continue;
                }

                if (is_array($fieldValue) && array_is_list($fieldValue)) {
                    $pointers = [];
                    foreach ($fieldValue as $item) {
                        if (!is_string($item) || trim($item) === '') {
                            continue;
                        }

                        $referenced = $this->fetchIncludedRecord($item, $readContext, $cache, $publicView);
                        if ($referenced === null) {
                            continue;
                        }

                        $refType = sprintf('%s--%s', $referenced->entityType, $referenced->bundle);
                        $pointers[] = [
                            'type' => $refType,
                            'id' => $referenced->id,
                        ];

                        $this->registerIncludedResource($referenced, $refType, $query, $publicView, $includedByKey);
                    }

                    if ($pointers !== []) {
                        $recordRelationships[$relationName] = [
                            'data' => $pointers,
                        ];
                    }
                }
            }

            if ($recordRelationships !== []) {
                $relationshipsById[$record->id] = $recordRelationships;
            }
        }

        return [$relationshipsById, array_values($includedByKey)];
    }

    /**
     * @param array<string, ResourceObject> $includedByKey
     */
    private function registerIncludedResource(
        EntityRecord $referenced,
        string $refType,
        ApiQuery $query,
        bool $publicView,
        array &$includedByKey,
    ): void {
        $cacheKey = $refType . ':' . $referenced->id;
        if (!isset($includedByKey[$cacheKey])) {
            $includedByKey[$cacheKey] = $this->serializer->serializeEntity(
                $referenced,
                FieldVisibility::sparseFieldsFor($referenced, $query),
                $publicView,
            );
        }
    }

    /**
     * @param array<string, ?EntityRecord> $cache
     */
    private function fetchIncludedRecord(
        string $id,
        ExecutionContext $context,
        array &$cache,
        bool $omitUnauthorized,
    ): ?EntityRecord {
        if (array_key_exists($id, $cache)) {
            return $cache[$id];
        }

        if (strlen($id) > self::MAX_ENTITY_ID_LENGTH) {
            return null;
        }

        if (count($cache) >= $this->maxResolvedIncludes) {
            return null;
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.get',
                input: ['id' => $id],
                context: $context,
            ));

            $record = EntityHydrator::hydrateRecord(EntityHydrator::requireRecordArray($result->data, 'entity'));
            $cache[$id] = $record;

            return $record;
        } catch (EntityNotFoundException|ValidationException) {
            $cache[$id] = null;

            return null;
        } catch (AuthorizationException $e) {
            if ($omitUnauthorized) {
                $cache[$id] = null;

                return null;
            }

            throw $e;
        }
    }
}
