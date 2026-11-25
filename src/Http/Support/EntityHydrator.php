<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http\Support;

use DateTimeImmutable;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Workflow\WorkflowState;
use Throwable;

final class EntityHydrator
{
    /**
     * @param array<array-key, mixed> $data
     *
     * @throws EntityException
     */
    public static function hydrateRecord(array $data): EntityRecord
    {
        $id = self::requireString($data, 'id');
        $entityType = self::requireString($data, 'entityType');
        $bundle = self::requireString($data, 'bundle');
        $revisionId = self::requireString($data, 'revisionId');
        $stateRaw = self::requireString($data, 'state');
        $createdAtRaw = self::requireString($data, 'createdAt');
        $updatedAtRaw = self::requireString($data, 'updatedAt');
        $createdBy = self::requireString($data, 'createdBy');
        $updatedBy = self::requireString($data, 'updatedBy');

        $rawFields = $data['fields'] ?? null;
        if (!is_array($rawFields)) {
            throw new EntityException('Serialized entity "fields" must be an array.');
        }

        /** @var array<string, mixed> $fields */
        $fields = [];
        foreach ($rawFields as $key => $value) {
            $fields[(string) $key] = $value;
        }

        $state = WorkflowState::tryFrom($stateRaw);
        if ($state === null) {
            throw new EntityException(sprintf('Serialized entity "%s" has invalid state "%s".', $id, $stateRaw));
        }

        try {
            $createdAt = new DateTimeImmutable($createdAtRaw);
            $updatedAt = new DateTimeImmutable($updatedAtRaw);
        } catch (Throwable $e) {
            throw new EntityException(sprintf('Serialized entity "%s" has invalid timestamp.', $id), 0, $e);
        }

        $displayLabel = $data['displayLabel'] ?? null;
        if ($displayLabel !== null && !is_string($displayLabel)) {
            throw new EntityException('Serialized entity field "displayLabel" must be a string.');
        }

        return new EntityRecord(
            id: $id,
            entityType: $entityType,
            bundle: $bundle,
            revisionId: $revisionId,
            state: $state,
            fields: $fields,
            createdAt: $createdAt,
            updatedAt: $updatedAt,
            createdBy: $createdBy,
            updatedBy: $updatedBy,
            displayLabel: $displayLabel,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @throws EntityException
     */
    public static function hydratePage(array $data): EntityPage
    {
        $rawItems = $data['items'] ?? null;
        if (!is_array($rawItems)) {
            throw new EntityException('Serialized entity page "items" must be an array.');
        }

        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                throw new EntityException('Serialized entity page item must be an array.');
            }

            /** @var array<string, mixed> $itemMap */
            $itemMap = $rawItem;
            $items[] = self::hydrateRecord($itemMap);
        }

        $total = $data['total'] ?? null;
        $limit = $data['limit'] ?? null;
        $offset = $data['offset'] ?? null;

        if (!is_int($total) || !is_int($limit) || !is_int($offset)) {
            throw new EntityException('Serialized entity page pagination fields must be integers.');
        }

        return new EntityPage(
            items: $items,
            total: $total,
            limit: $limit,
            offset: $offset,
        );
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new EntityException(sprintf('Serialized entity field "%s" must be a string.', $key));
        }

        return $value;
    }
}
