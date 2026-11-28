<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http;

use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Http\Support\EntityHydrator;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Model\EntityRecord;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final readonly class ContentController
{
    public function __construct(
        private OperationBus $operationBus,
        private QueryParserInterface $queryParser,
        private ResourceSerializerInterface $serializer,
        private ApiResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $query = $this->queryParser->parse($this->responder->queryParams($request));

            $input = [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'limit' => $query->limit,
                'offset' => $query->offset,
            ];

            if ($query->filters !== []) {
                $input['filters'] = $query->filters;
            }

            if ($query->sort !== []) {
                $input['sort'] = $query->sort;
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.list',
                input: $input,
                context: $context,
            ));

            $page = EntityHydrator::hydratePage($result->data);
            [$relationshipsById, $included] = $this->resolveIncludes(
                records: $page->items,
                query: $query,
                context: $context,
            );

            $document = $this->serializer->serializeCollection(
                page: $page,
                basePath: $request->getUri()->getPath(),
                query: $query,
                included: $included,
            );

            if ($relationshipsById !== [] && is_array($document->data)) {
                $updatedItems = [];
                foreach ($document->data as $resource) {
                    $relationships = $relationshipsById[$resource->id] ?? $resource->relationships;
                    $updatedItems[] = $relationships !== []
                        ? new ResourceObject(
                            type: $resource->type,
                            id: $resource->id,
                            attributes: $resource->attributes,
                            relationships: $relationships,
                            meta: $resource->meta,
                        )
                        : $resource;
                }

                $document = new JsonApiDocument(
                    data: $updatedItems,
                    included: $document->included,
                    meta: $document->meta,
                    links: $document->links,
                );
            }

            return $this->responder->jsonApi($document, $request, 200);
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $query = $this->queryParser->parse($this->responder->queryParams($request));
            $context = $this->responder->createExecutionContext(
                request: $request,
                mutating: true,
                dryRun: $query->dryRun,
            );
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $body = $this->responder->decodeJsonBody($request);

            $parsed = $this->parseCreatePayload($body, $entityType, $bundle);

            $input = [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'fields' => $parsed['fields'],
            ];

            if ($parsed['state'] !== null) {
                $input['state'] = $parsed['state'];
            }

            if ($parsed['log_message'] !== null) {
                $input['log_message'] = $parsed['log_message'];
            }

            if ($parsed['id'] !== null) {
                $input['id'] = $parsed['id'];
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.create',
                input: $input,
                context: $context,
            ));

            $record = EntityHydrator::hydrateRecord($this->requireRecordArray($result->data, 'entity'));
            $resource = $this->serializer->serializeEntity(
                $record,
                $this->resolveSparseFieldsFor($record, $query),
            );

            $selfPath = sprintf('/api/v1/content/%s/%s/%s', $entityType, $bundle, $record->id);
            $meta = [
                'dryRun' => $result->dryRun,
                'diff' => $result->data['diff'] ?? null,
            ];

            if ($result->dryRun) {
                return $this->responder->jsonApi(
                    document: new JsonApiDocument(
                        data: $resource,
                        meta: $meta,
                    ),
                    request: $request,
                    status: 200,
                );
            }

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resource,
                    meta: $meta,
                    links: ['self' => $selfPath],
                ),
                request: $request,
                status: 201,
                headers: ['Location' => $selfPath],
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function get(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $id = $this->responder->requireRouteParam($request, 'id');
            $query = $this->queryParser->parse($this->responder->queryParams($request));

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.get',
                input: ['id' => $id],
                context: $context,
            ));

            $record = EntityHydrator::hydrateRecord($this->requireRecordArray($result->data, 'entity'));
            if ($record->entityType !== $entityType || $record->bundle !== $bundle) {
                throw EntityNotFoundException::forId($id);
            }

            [$relationshipsById, $included] = $this->resolveIncludes(
                records: [$record],
                query: $query,
                context: $context,
            );

            $resource = $this->serializer->serializeEntity(
                $record,
                $this->resolveSparseFieldsFor($record, $query),
            );

            $relationships = $relationshipsById[$record->id] ?? [];
            if ($relationships !== []) {
                $resource = new ResourceObject(
                    type: $resource->type,
                    id: $resource->id,
                    attributes: $resource->attributes,
                    relationships: $relationships,
                    meta: $resource->meta,
                );
            }

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resource,
                    included: $included,
                    links: ['self' => $request->getUri()->getPath()],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $query = $this->queryParser->parse($this->responder->queryParams($request));
            $context = $this->responder->createExecutionContext(
                request: $request,
                mutating: true,
                dryRun: $query->dryRun,
            );
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $id = $this->responder->requireRouteParam($request, 'id');
            $body = $this->responder->decodeJsonBody($request);

            $parsed = $this->parseUpdatePayload($body, $entityType, $bundle, $id);

            $input = [
                'id' => $id,
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'fields' => $parsed['fields'],
            ];

            if ($parsed['log_message'] !== null) {
                $input['log_message'] = $parsed['log_message'];
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.update',
                input: $input,
                context: $context,
            ));

            $record = EntityHydrator::hydrateRecord($this->requireRecordArray($result->data, 'entity'));
            $resource = $this->serializer->serializeEntity(
                $record,
                $this->resolveSparseFieldsFor($record, $query),
            );

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resource,
                    meta: [
                        'dryRun' => $result->dryRun,
                        'diff' => $result->data['diff'] ?? null,
                    ],
                    links: ['self' => $request->getUri()->getPath()],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $query = $this->queryParser->parse($this->responder->queryParams($request));
            $context = $this->responder->createExecutionContext(
                request: $request,
                mutating: true,
                dryRun: $query->dryRun,
            );
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $id = $this->responder->requireRouteParam($request, 'id');

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.delete',
                input: [
                    'id' => $id,
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                ],
                context: $context,
            ));

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: null,
                    meta: [
                        'id' => $result->data['id'] ?? $id,
                        'deleted' => $result->data['deleted'] ?? !$result->dryRun,
                        'dryRun' => $result->dryRun,
                        'diff' => $result->data['diff'] ?? null,
                    ],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function revisions(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $id = $this->responder->requireRouteParam($request, 'id');

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.revisions',
                input: ['id' => $id],
                context: $context,
            ));

            $rawRevisions = $result->data['revisions'] ?? [];
            $resources = [];

            if (is_array($rawRevisions)) {
                foreach ($rawRevisions as $index => $revision) {
                    if (!is_array($revision)) {
                        continue;
                    }

                    if ($index === 0) {
                        $revEntityType = $revision['entityType'] ?? null;
                        $revBundle = $revision['bundle'] ?? null;
                        if ($revEntityType !== $entityType || $revBundle !== $bundle) {
                            throw EntityNotFoundException::forId($id);
                        }
                    }

                    $revisionId = $revision['revisionId'] ?? null;
                    if (!is_string($revisionId) || $revisionId === '') {
                        continue;
                    }

                    $attributes = $revision;
                    unset($attributes['revisionId']);

                    /** @var array<string, mixed> $typedAttributes */
                    $typedAttributes = [];
                    foreach ($attributes as $k => $v) {
                        $typedAttributes[(string) $k] = $v;
                    }

                    $resources[] = new ResourceObject(
                        type: 'entity-revision',
                        id: $revisionId,
                        attributes: $typedAttributes,
                    );
                }
            }

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resources,
                    meta: [
                        'entityId' => $result->data['entity_id'] ?? $id,
                        'count' => $result->data['count'] ?? count($resources),
                    ],
                    links: ['self' => $request->getUri()->getPath()],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function transition(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $query = $this->queryParser->parse($this->responder->queryParams($request));
            $context = $this->responder->createExecutionContext(
                request: $request,
                mutating: true,
                dryRun: $query->dryRun,
            );
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $id = $this->responder->requireRouteParam($request, 'id');
            $body = $this->responder->decodeJsonBody($request);

            $parsed = $this->parseTransitionPayload($body, $entityType, $bundle, $id);

            $input = [
                'id' => $id,
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'state' => $parsed['state'],
            ];

            if ($parsed['log_message'] !== null) {
                $input['log_message'] = $parsed['log_message'];
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.transition',
                input: $input,
                context: $context,
            ));

            $record = EntityHydrator::hydrateRecord($this->requireRecordArray($result->data, 'entity'));
            $resource = $this->serializer->serializeEntity(
                $record,
                $this->resolveSparseFieldsFor($record, $query),
            );

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resource,
                    meta: [
                        'dryRun' => $result->dryRun,
                        'diff' => $result->data['diff'] ?? null,
                    ],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    /**
     * @param list<EntityRecord> $records
     *
     * @return array{0: array<string, array<string, mixed>>, 1: list<ResourceObject>}
     */
    private function resolveIncludes(array $records, ApiQuery $query, ExecutionContext $context): array
    {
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
        /** @var array<string, ResourceObject> $includedByKey */
        $includedByKey = [];
        /** @var array<string, array<string, mixed>> $relationshipsById */
        $relationshipsById = [];

        foreach ($records as $record) {
            $recordRelationships = [];

            foreach ($query->include as $relationName) {
                if (!array_key_exists($relationName, $record->fields)) {
                    continue;
                }

                $fieldValue = $record->fields[$relationName];

                if (is_string($fieldValue) && trim($fieldValue) !== '') {
                    $referenced = $this->fetchIncludedRecord($fieldValue, $readContext, $cache);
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

                    $cacheKey = $refType . ':' . $referenced->id;
                    if (!isset($includedByKey[$cacheKey])) {
                        $includedByKey[$cacheKey] = $this->serializer->serializeEntity(
                            $referenced,
                            $this->resolveSparseFieldsFor($referenced, $query),
                        );
                    }
                    continue;
                }

                if (is_array($fieldValue) && array_is_list($fieldValue)) {
                    $pointers = [];
                    foreach ($fieldValue as $item) {
                        if (!is_string($item) || trim($item) === '') {
                            continue;
                        }

                        $referenced = $this->fetchIncludedRecord($item, $readContext, $cache);
                        if ($referenced === null) {
                            continue;
                        }

                        $refType = sprintf('%s--%s', $referenced->entityType, $referenced->bundle);
                        $pointers[] = [
                            'type' => $refType,
                            'id' => $referenced->id,
                        ];

                        $cacheKey = $refType . ':' . $referenced->id;
                        if (!isset($includedByKey[$cacheKey])) {
                            $includedByKey[$cacheKey] = $this->serializer->serializeEntity(
                                $referenced,
                                $this->resolveSparseFieldsFor($referenced, $query),
                            );
                        }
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
     * @param array<string, ?EntityRecord> $cache
     */
    private function fetchIncludedRecord(
        string $id,
        ExecutionContext $context,
        array &$cache,
    ): ?EntityRecord {
        if (array_key_exists($id, $cache)) {
            return $cache[$id];
        }

        try {
            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.get',
                input: ['id' => $id],
                context: $context,
            ));

            $record = EntityHydrator::hydrateRecord($this->requireRecordArray($result->data, 'entity'));
            $cache[$id] = $record;

            return $record;
        } catch (EntityNotFoundException) {
            $cache[$id] = null;

            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function resolveSparseFieldsFor(EntityRecord $entity, ApiQuery $query): array
    {
        $resourceType = sprintf('%s--%s', $entity->entityType, $entity->bundle);

        return $query->sparseFields[$resourceType]
            ?? $query->sparseFields[$entity->bundle]
            ?? [];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{fields: array<string, mixed>, state: ?string, log_message: ?string, id: ?string}
     */
    private function parseCreatePayload(array $body, string $entityType, string $bundle): array
    {
        $expectedType = sprintf('%s--%s', $entityType, $bundle);

        if (array_key_exists('data', $body)) {
            $data = $this->requireObject($body['data'], 'data');
            $this->assertOptionalMatchingType($data, $expectedType, 'data.type');

            $fields = array_key_exists('attributes', $data)
                ? $this->requireObject($data['attributes'], 'data.attributes')
                : [];

            if (array_key_exists('relationships', $data)) {
                $relationships = $this->requireObject($data['relationships'], 'data.relationships');
                $fields = array_merge($fields, $this->extractRelationshipFields($relationships));
            }

            $state = null;
            if (array_key_exists('state', $fields)) {
                $state = $this->requireStringValue($fields['state'], 'data.attributes.state');
                unset($fields['state']);
            } elseif (array_key_exists('state', $body)) {
                $state = $this->requireStringValue($body['state'], 'state');
            }

            $id = array_key_exists('id', $data) ? $this->requireStringValue($data['id'], 'data.id') : null;
            $logMessage = $this->extractLogMessage($body);

            return [
                'fields' => $fields,
                'state' => $state,
                'log_message' => $logMessage,
                'id' => $id,
            ];
        }

        if (!array_key_exists('fields', $body)) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError('', 'Request body must contain a "data" or "fields" object.', 'required'),
                ]),
            );
        }

        $fields = $this->requireObject($body['fields'], 'fields');
        $state = array_key_exists('state', $body) ? $this->requireStringValue($body['state'], 'state') : null;
        $id = array_key_exists('id', $body) ? $this->requireStringValue($body['id'], 'id') : null;
        $logMessage = $this->extractLogMessage($body);

        return [
            'fields' => $fields,
            'state' => $state,
            'log_message' => $logMessage,
            'id' => $id,
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{fields: array<string, mixed>, log_message: ?string}
     */
    private function parseUpdatePayload(array $body, string $entityType, string $bundle, string $id): array
    {
        $expectedType = sprintf('%s--%s', $entityType, $bundle);

        if (array_key_exists('data', $body)) {
            $data = $this->requireObject($body['data'], 'data');
            $this->assertOptionalMatchingType($data, $expectedType, 'data.type');
            $this->assertOptionalMatchingId($data, $id, 'data.id');

            $fields = array_key_exists('attributes', $data)
                ? $this->requireObject($data['attributes'], 'data.attributes')
                : [];

            if (array_key_exists('relationships', $data)) {
                $relationships = $this->requireObject($data['relationships'], 'data.relationships');
                $fields = array_merge($fields, $this->extractRelationshipFields($relationships));
            }

            return [
                'fields' => $fields,
                'log_message' => $this->extractLogMessage($body),
            ];
        }

        if (!array_key_exists('fields', $body)) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError('', 'Request body must contain a "data" or "fields" object.', 'required'),
                ]),
            );
        }

        return [
            'fields' => $this->requireObject($body['fields'], 'fields'),
            'log_message' => $this->extractLogMessage($body),
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{state: string, log_message: ?string}
     */
    private function parseTransitionPayload(array $body, string $entityType, string $bundle, string $id): array
    {
        $expectedType = sprintf('%s--%s', $entityType, $bundle);

        if (array_key_exists('data', $body)) {
            $data = $this->requireObject($body['data'], 'data');
            $this->assertOptionalMatchingType($data, $expectedType, 'data.type');
            $this->assertOptionalMatchingId($data, $id, 'data.id');

            $attributes = array_key_exists('attributes', $data)
                ? $this->requireObject($data['attributes'], 'data.attributes')
                : [];

            if (!array_key_exists('state', $attributes)) {
                throw ValidationException::fromResult(
                    ValidationResult::invalid([
                        new ValidationError('data.attributes.state', 'Target workflow state is required.', 'required'),
                    ]),
                );
            }

            $logMessage = array_key_exists('log_message', $attributes)
                ? $this->requireStringValue($attributes['log_message'], 'data.attributes.log_message')
                : $this->extractLogMessage($body);

            return [
                'state' => $this->requireStringValue($attributes['state'], 'data.attributes.state'),
                'log_message' => $logMessage,
            ];
        }

        if (!array_key_exists('state', $body)) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError('state', 'Target workflow state is required.', 'required'),
                ]),
            );
        }

        return [
            'state' => $this->requireStringValue($body['state'], 'state'),
            'log_message' => $this->extractLogMessage($body),
        ];
    }

    /**
     * @param array<string, mixed> $relationships
     *
     * @return array<string, mixed>
     */
    private function extractRelationshipFields(array $relationships): array
    {
        $fields = [];

        foreach ($relationships as $name => $rawRelationship) {
            if (!is_array($rawRelationship) || !array_key_exists('data', $rawRelationship)) {
                throw ValidationException::fromResult(
                    ValidationResult::invalid([
                        new ValidationError(
                            sprintf('data.relationships.%s', $name),
                            sprintf('Relationship "%s" must contain a "data" member.', $name),
                            'required',
                        ),
                    ]),
                );
            }

            $relData = $rawRelationship['data'];
            if ($relData === null) {
                $fields[$name] = null;
                continue;
            }

            if (is_array($relData) && !array_is_list($relData)) {
                $targetId = $relData['id'] ?? null;
                if (!is_string($targetId) || trim($targetId) === '') {
                    throw ValidationException::fromResult(
                        ValidationResult::invalid([
                            new ValidationError(
                                sprintf('data.relationships.%s.data.id', $name),
                                sprintf('Relationship "%s" resource identifier must specify a non-empty string "id".', $name),
                                'type',
                            ),
                        ]),
                    );
                }

                $fields[$name] = $targetId;
                continue;
            }

            if (is_array($relData) && array_is_list($relData)) {
                $ids = [];
                foreach ($relData as $idx => $item) {
                    if (!is_array($item) || !is_string($item['id'] ?? null) || trim($item['id']) === '') {
                        throw ValidationException::fromResult(
                            ValidationResult::invalid([
                                new ValidationError(
                                    sprintf('data.relationships.%s.data.%d.id', $name, $idx),
                                    sprintf('Relationship "%s" item at index %d must specify a non-empty string "id".', $name, $idx),
                                    'type',
                                ),
                            ]),
                        );
                    }

                    $ids[] = $item['id'];
                }

                $fields[$name] = $ids;
                continue;
            }

            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError(
                        sprintf('data.relationships.%s.data', $name),
                        sprintf('Relationship "%s" data must be null, a resource identifier object, or a list of identifiers.', $name),
                        'type',
                    ),
                ]),
            );
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function extractLogMessage(array $body): ?string
    {
        if (array_key_exists('log_message', $body)) {
            return $this->requireStringValue($body['log_message'], 'log_message');
        }

        if (array_key_exists('meta', $body) && is_array($body['meta'])) {
            if (array_key_exists('log_message', $body['meta'])) {
                return $this->requireStringValue($body['meta']['log_message'], 'meta.log_message');
            }

            if (array_key_exists('logMessage', $body['meta'])) {
                return $this->requireStringValue($body['meta']['logMessage'], 'meta.logMessage');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertOptionalMatchingType(array $data, string $expectedType, string $path): void
    {
        if (!array_key_exists('type', $data)) {
            return;
        }

        $actualType = $this->requireStringValue($data['type'], $path);
        if ($actualType !== $expectedType) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError(
                        $path,
                        sprintf('Resource type "%s" does not match endpoint type "%s".', $actualType, $expectedType),
                        'const',
                    ),
                ]),
            );
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function assertOptionalMatchingId(array $data, string $expectedId, string $path): void
    {
        if (!array_key_exists('id', $data)) {
            return;
        }

        $actualId = $this->requireStringValue($data['id'], $path);
        if ($actualId !== $expectedId) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError(
                        $path,
                        sprintf('Resource ID "%s" does not match endpoint ID "%s".', $actualId, $expectedId),
                        'const',
                    ),
                ]),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function requireObject(mixed $value, string $path): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError($path, sprintf('Field "%s" must be an object.', $path), 'type'),
                ]),
            );
        }

        $result = [];
        foreach ($value as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    private function requireStringValue(mixed $value, string $path): string
    {
        if (!is_string($value)) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError($path, sprintf('Field "%s" must be a string.', $path), 'type'),
                ]),
            );
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function requireRecordArray(array $data, string $key): array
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
}
