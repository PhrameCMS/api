<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http;

use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\OperationBus;
use PhrameCms\Core\Operation\OperationRequest;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

final readonly class ConfigController
{
    public function __construct(
        private OperationBus $operationBus,
        private QueryParserInterface $queryParser,
        private ApiResponder $responder,
    ) {}

    public function list(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $queryParams = $request->getQueryParams();
            $input = [];

            if (array_key_exists('prefix', $queryParams)) {
                if (!is_string($queryParams['prefix'])) {
                    throw ValidationException::fromResult(
                        ValidationResult::invalid([
                            new ValidationError('prefix', 'Query parameter "prefix" must be a string.', 'type'),
                        ]),
                    );
                }

                $input['prefix'] = $queryParams['prefix'];
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.list',
                input: $input,
                context: $context,
            ));

            $names = $result->data['names'] ?? [];
            $resources = [];
            if (is_array($names)) {
                foreach ($names as $name) {
                    if (is_string($name) && $name !== '') {
                        $resources[] = new ResourceObject(type: 'config', id: $name);
                    }
                }
            }

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: $resources,
                    meta: ['count' => $result->data['count'] ?? count($resources)],
                    links: ['self' => $request->getUri()->getPath()],
                ),
                request: $request,
                status: 200,
            );
        } catch (Throwable $e) {
            return $this->responder->fromThrowable($e, $request);
        }
    }

    public function get(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $name = $this->responder->requireRouteParam($request, 'name');

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.get',
                input: ['name' => $name],
                context: $context,
            ));

            if (($result->data['exists'] ?? false) !== true) {
                return $this->responder->notFound(
                    sprintf('Configuration "%s" was not found.', $name),
                    $request,
                );
            }

            $attributes = is_array($result->data['data'] ?? null)
                ? $this->normalizeAssoc($result->data['data'])
                : [];
            $meta = is_string($result->data['hash'] ?? null)
                ? ['hash' => $result->data['hash']]
                : [];

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: new ResourceObject(
                        type: 'config',
                        id: $name,
                        attributes: $attributes,
                        meta: $meta,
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

    public function set(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $query = $this->queryParser->parse($this->responder->queryParams($request));
            $context = $this->responder->createExecutionContext(
                request: $request,
                mutating: true,
                dryRun: $query->dryRun,
            );
            $name = $this->responder->requireRouteParam($request, 'name');
            $body = $this->responder->decodeJsonBody($request);

            $parsed = $this->parseSetPayload($body, $name);

            $input = [
                'name' => $name,
                'data' => $parsed['data'],
            ];

            if ($parsed['reason'] !== null) {
                $input['reason'] = $parsed['reason'];
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.set',
                input: $input,
                context: $context,
            ));

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: new ResourceObject(
                        type: 'config',
                        id: $name,
                        attributes: $parsed['data'],
                    ),
                    meta: [
                        'changed' => $result->data['changed'] ?? false,
                        'dryRun' => $result->dryRun,
                        'snapshotId' => $result->data['snapshot_id'] ?? null,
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
            $queryParams = $this->responder->queryParams($request);
            unset($queryParams['reason']);
            $query = $this->queryParser->parse($queryParams);
            $context = $this->responder->createExecutionContext(
                request: $request,
                mutating: true,
                dryRun: $query->dryRun,
            );
            $name = $this->responder->requireRouteParam($request, 'name');

            $input = ['name' => $name];
            $reason = $this->extractDeleteReason($request);
            if ($reason !== null) {
                $input['reason'] = $reason;
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.delete',
                input: $input,
                context: $context,
            ));

            if ($result->beforeHash === null) {
                return $this->responder->notFound(
                    sprintf('Configuration "%s" was not found.', $name),
                    $request,
                );
            }

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: null,
                    meta: [
                        'name' => $result->data['name'] ?? $name,
                        'deleted' => !$result->dryRun && (($result->data['deleted'] ?? false) === true),
                        'dryRun' => $result->dryRun,
                        'snapshotId' => $result->data['snapshot_id'] ?? null,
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

    public function diff(ServerRequestInterface $request): ResponseInterface
    {
        try {
            $context = $this->responder->createExecutionContext($request, mutating: false);
            $queryParams = $this->responder->queryParams($request);
            $allowedParams = ['prefix', 'snapshot_id'];
            $errors = [];
            $input = [];

            foreach ($queryParams as $param => $value) {
                if (!in_array($param, $allowedParams, true)) {
                    $errors[] = new ValidationError(
                        path: $param,
                        message: sprintf('Unknown query parameter "%s". Allowed parameters: prefix, snapshot_id.', $param),
                        keyword: 'additionalProperties',
                    );
                    continue;
                }

                if (!is_string($value)) {
                    $errors[] = new ValidationError(
                        path: $param,
                        message: sprintf('Query parameter "%s" must be a string.', $param),
                        keyword: 'type',
                    );
                    continue;
                }

                $input[$param] = $value;
            }

            if ($errors !== []) {
                throw ValidationException::fromResult(ValidationResult::invalid($errors));
            }

            $result = $this->operationBus->execute(new OperationRequest(
                operation: 'config.diff',
                input: $input,
                context: $context,
            ));

            return $this->responder->jsonApi(
                document: new JsonApiDocument(
                    data: null,
                    meta: [
                        'empty' => $result->data['empty'] ?? true,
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

    /**
     * @param array<string, mixed> $body
     *
     * @return array{data: array<string, mixed>, reason: ?string}
     */
    private function parseSetPayload(array $body, string $expectedName): array
    {
        if (array_key_exists('data', $body)) {
            $rawData = $body['data'];
            if (!is_array($rawData) || ($rawData !== [] && array_is_list($rawData))) {
                throw ValidationException::fromResult(
                    ValidationResult::invalid([
                        new ValidationError('data', 'Field "data" must be a JSON object.', 'type'),
                    ]),
                );
            }

            $dataMap = $this->normalizeAssoc($rawData);
            $isJsonApiResource = array_key_exists('attributes', $dataMap)
                && (($dataMap['type'] ?? null) === 'config'
                    || array_diff(array_keys($dataMap), ['type', 'id', 'attributes']) === []);

            if ($isJsonApiResource) {
                if (array_key_exists('type', $dataMap) && $dataMap['type'] !== 'config') {
                    throw ValidationException::fromResult(
                        ValidationResult::invalid([
                            new ValidationError('data.type', 'Configuration resource type must be "config".', 'const'),
                        ]),
                    );
                }

                if (array_key_exists('id', $dataMap) && $dataMap['id'] !== $expectedName) {
                    throw ValidationException::fromResult(
                        ValidationResult::invalid([
                            new ValidationError(
                                'data.id',
                                sprintf('Resource ID "%s" does not match config name "%s".', is_string($dataMap['id']) ? $dataMap['id'] : '', $expectedName),
                                'const',
                            ),
                        ]),
                    );
                }

                $rawAttributes = $dataMap['attributes'];
                if (!is_array($rawAttributes) || ($rawAttributes !== [] && array_is_list($rawAttributes))) {
                    throw ValidationException::fromResult(
                        ValidationResult::invalid([
                            new ValidationError('data.attributes', 'Field "data.attributes" must be a JSON object.', 'type'),
                        ]),
                    );
                }

                $reason = $this->extractReason($body);

                return [
                    'data' => $this->normalizeAssoc($rawAttributes),
                    'reason' => $reason,
                ];
            }

            return [
                'data' => $dataMap,
                'reason' => $this->extractReason($body),
            ];
        }

        return [
            'data' => $body,
            'reason' => null,
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function extractReason(array $body): ?string
    {
        $rawReason = null;
        $path = 'reason';

        if (array_key_exists('reason', $body)) {
            $rawReason = $body['reason'];
        } elseif (array_key_exists('meta', $body) && is_array($body['meta']) && array_key_exists('reason', $body['meta'])) {
            $rawReason = $body['meta']['reason'];
            $path = 'meta.reason';
        }

        if ($rawReason === null) {
            return null;
        }

        if (!is_string($rawReason)) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError($path, sprintf('Field "%s" must be a string.', $path), 'type'),
                ]),
            );
        }

        return $rawReason;
    }

    private function extractDeleteReason(ServerRequestInterface $request): ?string
    {
        $queryParams = $request->getQueryParams();
        if (array_key_exists('reason', $queryParams)) {
            if (!is_string($queryParams['reason'])) {
                throw ValidationException::fromResult(
                    ValidationResult::invalid([
                        new ValidationError('reason', 'Query parameter "reason" must be a string.', 'type'),
                    ]),
                );
            }

            return $queryParams['reason'];
        }

        $rawBody = (string) $request->getBody();
        if (trim($rawBody) === '') {
            return null;
        }

        $body = $this->responder->decodeJsonString($rawBody);

        return $this->extractReason($body);
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function normalizeAssoc(array $data): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }
}
