<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http;

use InvalidArgumentException;
use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Http\Support\ContentPayloadParser;
use PhrameCms\Api\Http\Support\EntityHydrator;
use PhrameCms\Api\Http\Support\IncludeResolver;
use PhrameCms\Api\Query\ApiQuery;
use PhrameCms\Api\Support\FieldVisibility;
use PhrameCms\Core\Contract\PolicyEnforcerInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Contract\EntitySchemaRegistryInterface;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Routing\Exception\HttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final readonly class ContentController
{
    public const int DEFAULT_MAX_RESOLVED_INCLUDES = 100;

    /** @var list<string> */
    private const array PUBLIC_REDACTED_QUERY_FIELDS = [
        'createdby',
        'created_by',
        'updatedby',
        'updated_by',
    ];

    private IncludeResolver $includeResolver;

    public function __construct(
        private OperationBus $operationBus,
        private QueryParserInterface $queryParser,
        private ResourceSerializerInterface $serializer,
        private ApiResponder $responder,
        private ?EntitySchemaRegistryInterface $schemaRegistry = null,
        private ?PolicyEnforcerInterface $policyEnforcer = null,
        int $maxResolvedIncludes = self::DEFAULT_MAX_RESOLVED_INCLUDES,
    ) {
        if ($maxResolvedIncludes < 1) {
            throw new InvalidArgumentException(sprintf(
                'Max resolved includes must be at least 1, got %d.',
                $maxResolvedIncludes,
            ));
        }

        $this->includeResolver = new IncludeResolver(
            operationBus: $operationBus,
            serializer: $serializer,
            schemaRegistry: $schemaRegistry,
            maxResolvedIncludes: $maxResolvedIncludes,
        );
    }

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $isAnonymous = $this->responder->isAnonymousRequest($request);
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $query = $this->queryParser->parse($this->responder->queryParams($request));

            if ($isAnonymous && $query->dryRun) {
                throw new HttpException(
                    statusCode: 401,
                    message: 'Authentication required.',
                    headers: ['WWW-Authenticate' => 'Bearer'],
                );
            }

            if ($isAnonymous) {
                $this->assertBundleReadAccess($context, $entityType, $bundle, 'entity.list', isAnonymous: true);
            }

            $this->assertNoRestrictedQueryFields($query, $context, $entityType, $bundle, $isAnonymous);

            $input = [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'limit' => $query->limit,
                'offset' => $query->offset,
            ];

            if ($query->filters !== []) {
                $input['filters'] = $query->filters;
            }

            if ($query->anyOf !== []) {
                $input['any_of'] = $query->anyOf;
            }

            if ($query->sort !== []) {
                $input['sort'] = $query->sort;
            }

            try {
                $result = $this->operationBus->execute(new OperationRequest(
                    operation: 'entity.list',
                    input: $input,
                    context: $context,
                ));
            } catch (AuthorizationException $e) {
                if ($isAnonymous) {
                    throw new HttpException(
                        statusCode: 401,
                        message: 'Authentication required.',
                        headers: ['WWW-Authenticate' => 'Bearer'],
                        previous: $e,
                    );
                }

                throw $e;
            }

            $page = EntityHydrator::hydratePage($result->data);
            [$relationshipsById, $included] = $this->includeResolver->resolve(
                records: $page->items,
                query: $query,
                context: $context,
                publicView: $isAnonymous,
            );

            $document = $this->serializer->serializeCollection(
                page: $page,
                basePath: $request->getUri()->getPath(),
                query: $query,
                included: $included,
                publicView: $isAnonymous,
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

            return $this->responder->cacheableJsonApi($document, $request, 200);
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

            $parsed = ContentPayloadParser::parseCreatePayload($body, $entityType, $bundle);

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

            $record = EntityHydrator::hydrateRecord(EntityHydrator::requireRecordArray($result->data, 'entity'));
            $resource = $this->serializer->serializeEntity(
                $record,
                FieldVisibility::sparseFieldsFor($record, $query),
            );

            $selfPath = sprintf('/api/v1/content/%s/%s/%s', $entityType, $bundle, rawurlencode($record->id));
            $meta = [
                'dry_run' => $result->dryRun,
                'diff' => FieldVisibility::redactDiff($result->data['diff'] ?? null, $this->schemaRegistry, $entityType, $bundle),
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
            $isAnonymous = $this->responder->isAnonymousRequest($request);
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');
            $id = $this->responder->requireRouteParam($request, 'id');
            $query = $this->queryParser->parse($this->responder->queryParams($request));

            if ($isAnonymous && $query->dryRun) {
                throw new HttpException(
                    statusCode: 401,
                    message: 'Authentication required.',
                    headers: ['WWW-Authenticate' => 'Bearer'],
                );
            }

            $this->assertBundleReadAccess($context, $entityType, $bundle, 'entity.get', isAnonymous: $isAnonymous);

            try {
                $result = $this->operationBus->execute(new OperationRequest(
                    operation: 'entity.get',
                    input: ['id' => $id],
                    context: $context,
                ));
            } catch (AuthorizationException $e) {
                if ($isAnonymous) {
                    if ($this->policyEnforcer !== null) {
                        throw EntityNotFoundException::forId($id);
                    }

                    throw new HttpException(
                        statusCode: 401,
                        message: 'Authentication required.',
                        headers: ['WWW-Authenticate' => 'Bearer'],
                        previous: $e,
                    );
                }

                if ($this->policyEnforcer !== null && $this->isCrossBundleReadDenial($e, $entityType, $bundle)) {
                    throw EntityNotFoundException::forId($id);
                }

                throw $e;
            }

            $record = EntityHydrator::hydrateRecord(EntityHydrator::requireRecordArray($result->data, 'entity'));
            if ($record->entityType !== $entityType || $record->bundle !== $bundle) {
                throw EntityNotFoundException::forId($id);
            }

            [$relationshipsById, $included] = $this->includeResolver->resolve(
                records: [$record],
                query: $query,
                context: $context,
                publicView: $isAnonymous,
            );

            $resource = $this->serializer->serializeEntity(
                $record,
                FieldVisibility::sparseFieldsFor($record, $query),
                $isAnonymous,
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

            return $this->responder->cacheableJsonApi(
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

            $parsed = ContentPayloadParser::parseUpdatePayload($body, $entityType, $bundle, $id);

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

            $record = EntityHydrator::hydrateRecord(EntityHydrator::requireRecordArray($result->data, 'entity'));
            $resource = $this->serializer->serializeEntity(
                $record,
                FieldVisibility::sparseFieldsFor($record, $query),
            );

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resource,
                    meta: [
                        'dry_run' => $result->dryRun,
                        'diff' => FieldVisibility::redactDiff($result->data['diff'] ?? null, $this->schemaRegistry, $entityType, $bundle),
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
                        'dry_run' => $result->dryRun,
                        'diff' => FieldVisibility::redactDiff($result->data['diff'] ?? null, $this->schemaRegistry, $entityType, $bundle),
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

            $this->assertBundlePermission(
                context: $context,
                entityType: $entityType,
                bundle: $bundle,
                operation: 'entity.revisions',
                permission: sprintf('entity.%s.%s.read', $entityType, $bundle),
            );

            try {
                $result = $this->operationBus->execute(new OperationRequest(
                    operation: 'entity.revisions',
                    input: ['id' => $id],
                    context: $context,
                ));
            } catch (AuthorizationException $e) {
                if ($this->policyEnforcer !== null && $this->isCrossBundleReadDenial($e, $entityType, $bundle)) {
                    throw EntityNotFoundException::forId($id);
                }

                throw $e;
            }

            $rawRevisions = $result->data['revisions'] ?? [];
            $hiddenFields = FieldVisibility::hiddenFields($this->schemaRegistry, $entityType, $bundle);
            $resources = [];

            if (is_array($rawRevisions)) {
                foreach ($rawRevisions as $index => $revision) {
                    if (!is_array($revision)) {
                        continue;
                    }

                    if ($index === 0) {
                        $revEntityType = $revision['entity_type'] ?? null;
                        $revBundle = $revision['bundle'] ?? null;
                        if ($revEntityType !== $entityType || $revBundle !== $bundle) {
                            throw EntityNotFoundException::forId($id);
                        }
                    }

                    $revisionId = $revision['revision_id'] ?? null;
                    if (!is_string($revisionId) || $revisionId === '') {
                        continue;
                    }

                    $attributes = $revision;
                    unset($attributes['revision_id']);

                    if ($hiddenFields !== [] && is_array($attributes['fields'] ?? null)) {
                        $attributes['fields'] = array_diff_key($attributes['fields'], $hiddenFields);
                    }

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
                        'entity_id' => $result->data['entity_id'] ?? $id,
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

            $parsed = ContentPayloadParser::parseTransitionPayload($body, $entityType, $bundle, $id);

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

            $record = EntityHydrator::hydrateRecord(EntityHydrator::requireRecordArray($result->data, 'entity'));
            $resource = $this->serializer->serializeEntity(
                $record,
                FieldVisibility::sparseFieldsFor($record, $query),
            );

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resource,
                    meta: [
                        'dry_run' => $result->dryRun,
                        'diff' => FieldVisibility::redactDiff($result->data['diff'] ?? null, $this->schemaRegistry, $entityType, $bundle),
                    ],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    private function assertBundlePermission(
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        string $operation,
        string $permission,
    ): void {
        if ($this->policyEnforcer === null) {
            return;
        }

        $this->policyEnforcer->assertAllowed(
            actor: $context->actor,
            operation: $operation,
            requiredPermissions: [$permission],
            context: [
                'entity_type' => $entityType,
                'bundle' => $bundle,
                'dry_run' => $context->dryRun,
                'correlation_id' => $context->correlationId,
            ],
        );
    }

    private function isCrossBundleReadDenial(
        AuthorizationException $exception,
        string $entityType,
        string $bundle,
    ): bool {
        $required = $exception->requiredPermissions();
        if ($required === []) {
            return false;
        }

        $expectedRead = sprintf('entity.%s.%s.read', $entityType, $bundle);
        $expectedReadPublished = sprintf('entity.%s.%s.read_published', $entityType, $bundle);

        foreach ($required as $permission) {
            if ($permission === $expectedRead || $permission === $expectedReadPublished) {
                return false;
            }
        }

        return true;
    }

    private function assertBundleReadAccess(
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        string $operation,
        bool $isAnonymous,
    ): void {
        if ($this->policyEnforcer === null) {
            return;
        }

        $readPermission = sprintf('entity.%s.%s.read', $entityType, $bundle);
        $readPublishedPermission = sprintf('entity.%s.%s.read_published', $entityType, $bundle);
        $policyContext = [
            'entity_type' => $entityType,
            'bundle' => $bundle,
            'dry_run' => $context->dryRun,
            'correlation_id' => $context->correlationId,
        ];

        try {
            $this->policyEnforcer->assertAllowed($context->actor, $operation, [$readPermission], $policyContext);

            return;
        } catch (AuthorizationException $readDenied) {
            try {
                $this->policyEnforcer->assertAllowed($context->actor, $operation, [$readPublishedPermission], $policyContext);

                return;
            } catch (AuthorizationException) {
                if ($isAnonymous) {
                    throw new HttpException(
                        statusCode: 401,
                        message: 'Authentication required.',
                        headers: ['WWW-Authenticate' => 'Bearer'],
                        previous: $readDenied,
                    );
                }

                throw $readDenied;
            }
        }
    }

    private function assertNoRestrictedQueryFields(
        ApiQuery $query,
        ExecutionContext $context,
        string $entityType,
        string $bundle,
        bool $isAnonymous,
    ): void {
        if ($query->filters === [] && $query->anyOf === [] && $query->sort === []) {
            return;
        }

        $hiddenFields = FieldVisibility::hiddenFields($this->schemaRegistry, $entityType, $bundle);
        $errors = [];

        foreach (array_keys($query->filters) as $field) {
            if ($this->isRestrictedQueryField($field, $hiddenFields, $isAnonymous)) {
                $errors[] = new ValidationError(
                    path: sprintf('filter.%s', $field),
                    message: sprintf('Field "%s" cannot be used in filters.', $field),
                    keyword: 'filter',
                );
            }
        }

        foreach ($query->anyOf as $index => $branch) {
            foreach (array_keys($branch) as $field) {
                if ($this->isRestrictedQueryField($field, $hiddenFields, $isAnonymous)) {
                    $errors[] = new ValidationError(
                        path: sprintf('filter.any_of.%d.%s', $index, $field),
                        message: sprintf('Field "%s" cannot be used in filters.', $field),
                        keyword: 'filter',
                    );
                }
            }
        }

        foreach ($query->sort as $index => $clause) {
            $field = $clause['field'];
            if ($this->isRestrictedQueryField($field, $hiddenFields, $isAnonymous)) {
                $errors[] = new ValidationError(
                    path: sprintf('sort.%d.field', $index),
                    message: sprintf('Field "%s" cannot be used for sorting.', $field),
                    keyword: 'sort',
                );
            }
        }

        if ($errors === []) {
            return;
        }

        if (!$isAnonymous) {
            $this->assertBundleReadAccess($context, $entityType, $bundle, 'entity.list', isAnonymous: false);
        }

        throw ValidationException::fromResult(ValidationResult::invalid($errors));
    }

    /**
     * @param array<string, true> $hiddenFields
     */
    private function isRestrictedQueryField(string $field, array $hiddenFields, bool $isAnonymous): bool
    {
        if (isset($hiddenFields[$field])) {
            return true;
        }

        return $isAnonymous && in_array(strtolower($field), self::PUBLIC_REDACTED_QUERY_FIELDS, true);
    }
}
