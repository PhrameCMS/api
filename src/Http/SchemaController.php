<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http;

use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use Throwable;

final readonly class SchemaController
{
    public function __construct(
        private OperationBus $operationBus,
        private ApiResponder $responder,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $entityType = $this->responder->optionalRouteParam($request, 'entity_type');

            $input = [];
            if ($entityType !== null) {
                $input['entity_type'] = $entityType;
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: $input,
                context: $context,
            ));

            $schemas = is_array($result->data['schemas'] ?? null)
                ? $result->data['schemas']
                : [];

            $resources = [];
            $normalizedSchemas = [];
            foreach ($schemas as $type => $bundles) {
                if (!is_string($type) || !is_array($bundles)) {
                    continue;
                }

                $normalizedBundles = [];
                foreach ($bundles as $bundle => $schema) {
                    if (!is_string($bundle) || !is_array($schema)) {
                        continue;
                    }

                    $normalizedSchema = $this->normalizeSchemaObjectMaps($schema);
                    $normalizedBundles[$bundle] = $normalizedSchema;
                    $resources[] = new ResourceObject(
                        type: 'entity-schema',
                        id: sprintf('%s.%s', $type, $bundle),
                        attributes: [
                            'entity_type' => $type,
                            'bundle' => $bundle,
                            'schema' => $normalizedSchema,
                        ],
                    );
                }

                $normalizedSchemas[$type] = $normalizedBundles === []
                    ? new stdClass()
                    : $normalizedBundles;
            }

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resources,
                    meta: ['schemas' => $normalizedSchemas === [] ? new stdClass() : $normalizedSchemas],
                    links: ['self' => $request->getUri()->getPath()],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $entityType = $this->responder->requireRouteParam($request, 'entity_type');
            $bundle = $this->responder->requireRouteParam($request, 'bundle');

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'entity.schema',
                input: [
                    'entity_type' => $entityType,
                    'bundle' => $bundle,
                ],
                context: $context,
            ));

            $rawSchema = $result->data['schema'] ?? null;
            $normalizedSchema = is_array($rawSchema)
                ? $this->normalizeSchemaObjectMaps($rawSchema)
                : $rawSchema;

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: new ResourceObject(
                        type: 'entity-schema',
                        id: sprintf('%s.%s', $entityType, $bundle),
                        attributes: [
                            'entity_type' => $entityType,
                            'bundle' => $bundle,
                            'schema' => $normalizedSchema,
                        ],
                    ),
                    links: ['self' => $request->getUri()->getPath()],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function normalizeSchemaObjectMaps(array $data): array
    {
        foreach ($data as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ($value === [] && $key === 'properties') {
                $data[$key] = new stdClass();
            } else {
                $data[$key] = $this->normalizeSchemaObjectMaps($value);
            }
        }

        return $data;
    }
}
