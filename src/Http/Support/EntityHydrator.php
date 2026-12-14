<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http\Support;

use DateTimeImmutable;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityPage;
use PhrameCms\Entity\Model\EntityRecord;
use PhrameCms\Entity\Workflow\WorkflowState;
use RuntimeException;
use Throwable;

final class EntityHydrator
{
    /**
     * @param array<array-key, mixed> $data
     *
     * @throws RuntimeException
     */
    public static function hydrateRecord(array $data): EntityRecord
    {
        $id = self::requireString($data, 'id');
        $entityType = self::requireString($data, 'entity_type');
        $bundle = self::requireString($data, 'bundle');
        $revisionId = self::requireString($data, 'revision_id');
        $stateRaw = self::requireString($data, 'state');
        $createdAtRaw = self::requireString($data, 'created_at');
        $updatedAtRaw = self::requireString($data, 'updated_at');
        $createdBy = self::requireString($data, 'created_by');
        $updatedBy = self::requireString($data, 'updated_by');

        $rawFields = $data['fields'] ?? null;
        if (!is_array($rawFields)) {
            throw new RuntimeException('Serialized entity "fields" must be an array.');
        }

        /** @var array<string, mixed> $fields */
        $fields = [];
        foreach ($rawFields as $key => $value) {
            $fields[(string) $key] = $value;
        }

        $state = WorkflowState::tryFrom($stateRaw);
        if ($state === null) {
            throw new RuntimeException(sprintf('Serialized entity "%s" has invalid state "%s".', $id, $stateRaw));
        }

        try {
            $createdAt = new DateTimeImmutable($createdAtRaw);
            $updatedAt = new DateTimeImmutable($updatedAtRaw);
        } catch (Throwable $e) {
            throw new RuntimeException(sprintf('Serialized entity "%s" has invalid timestamp.', $id), 0, $e);
        }

        $displayLabel = $data['display_label'] ?? null;
        if ($displayLabel !== null && !is_string($displayLabel)) {
            throw new RuntimeException('Serialized entity field "display_label" must be a string.');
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
     * @throws RuntimeException
     */
    public static function hydratePage(array $data): EntityPage
    {
        $rawItems = $data['items'] ?? null;
        if (!is_array($rawItems)) {
            throw new RuntimeException('Serialized entity page "items" must be an array.');
        }

        $items = [];
        foreach ($rawItems as $rawItem) {
            if (!is_array($rawItem)) {
                throw new RuntimeException('Serialized entity page item must be an array.');
            }

            /** @var array<string, mixed> $itemMap */
            $itemMap = $rawItem;
            $items[] = self::hydrateRecord($itemMap);
        }

        $total = $data['total'] ?? null;
        $limit = $data['limit'] ?? null;
        $offset = $data['offset'] ?? null;

        if (!is_int($total) || !is_int($limit) || !is_int($offset)) {
            throw new RuntimeException('Serialized entity page pagination fields must be integers.');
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
     *
     * @return array<string, mixed>
     */
    public static function requireRecordArray(array $data, string $key): array
    {
        $record = $data[$key] ?? null;
        if (!is_array($record)) {
            throw new EntityNotFoundException('Entity payload missing from operation result.');
        }

        /** @var array<string, mixed> $typed */
        $typed = [];
        foreach ($record as $k => $v) {
            $typed[(string) $k] = $v;
        }

        return $typed;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private static function requireString(array $data, string $key): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value)) {
            throw new RuntimeException(sprintf('Serialized entity field "%s" must be a string.', $key));
        }

        return $value;
    }
}
