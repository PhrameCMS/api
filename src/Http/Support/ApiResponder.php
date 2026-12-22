<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http\Support;

use InvalidArgumentException;
use JsonException;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Config\Exception\ConfigException;
use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Config\Exception\InvalidConfigNameException;
use PhrameCms\Config\Exception\SnapshotNotFoundException;
use PhrameCms\Core\Contract\ActorInterface;
use PhrameCms\Core\Contract\LoggerChannelFactoryInterface;
use PhrameCms\Core\Exception\AuthorizationException;
use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Operation\ExecutionContext;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;
use PhrameCms\Entity\Exception\EntityException;
use PhrameCms\Entity\Exception\EntityNotFoundException;
use PhrameCms\Entity\Exception\EntityReferencedException;
use PhrameCms\Entity\Exception\InvalidWorkflowTransitionException;
use PhrameCms\Entity\Exception\SchemaConflictException;
use PhrameCms\Routing\Exception\HttpException;
use PhrameCms\Routing\Exception\RouteNotFoundException;
use PhrameCms\Routing\Http\ProblemDetails;
use PhrameCms\Routing\Http\ProblemDetailsResponder;
use PhrameCms\Routing\Http\ProblemType;
use PhrameCms\Routing\HttpKernel;
use PhrameCms\Routing\Route;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Throwable;

final readonly class ApiResponder
{
    public const string JSON_CONTENT_TYPE = 'application/json';
    public const string JSON_API_CONTENT_TYPE = 'application/vnd.api+json';
    public const string ACTOR_ATTRIBUTE = 'phrame.actor';
    public const string ANONYMOUS_ATTRIBUTE = 'phrame.anonymous';
    public const string IDEMPOTENCY_KEY_HEADER = 'Idempotency-Key';
    public const string UNAUTHORIZED_TYPE = ProblemType::UNAUTHORIZED;
    public const string NOT_FOUND_TYPE = ProblemType::NOT_FOUND;
    public const int DEFAULT_PUBLIC_CACHE_MAX_AGE = 60;
    public const string AUTHENTICATED_CACHE_CONTROL = 'private, no-store';
    public const string LOG_CHANNEL = 'api';

    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private ProblemDetailsResponder $problemDetailsResponder,
        private int $publicCacheMaxAge = self::DEFAULT_PUBLIC_CACHE_MAX_AGE,
        private ?LoggerChannelFactoryInterface $loggerFactory = null,
    ) {
        if ($publicCacheMaxAge < 0) {
            throw new InvalidArgumentException(sprintf(
                'Public cache max-age must be non-negative, got %d.',
                $publicCacheMaxAge,
            ));
        }
    }

    public function isAnonymousRequest(ServerRequestInterface $request): bool
    {
        return $request->getAttribute(self::ANONYMOUS_ATTRIBUTE) === true;
    }

    /**
     * @param array<string, string> $headers
     */
    public function cacheableJsonApi(
        JsonApiDocument $document,
        ServerRequestInterface $request,
        int $status = 200,
        array $headers = [],
        ?int $publicMaxAge = null,
    ): ResponseInterface {
        if (!$this->isAnonymousRequest($request) || $status !== 200) {
            $response = $this->jsonApi($document, $request, $status, $headers)
                ->withHeader('Cache-Control', self::AUTHENTICATED_CACHE_CONTROL);

            return VaryHeader::merge($response, ['Authorization', 'Accept']);
        }

        $maxAge = $publicMaxAge ?? $this->publicCacheMaxAge;
        if ($maxAge < 0) {
            throw new InvalidArgumentException(sprintf(
                'Public cache max-age must be non-negative, got %d.',
                $maxAge,
            ));
        }

        $encoded = json_encode(
            $document->toArray(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );
        $etag = '"' . hash('sha256', $encoded) . '"';
        $cacheControl = sprintf('public, max-age=%d', $maxAge);

        if (self::matchesIfNoneMatch($request, $etag)) {
            $response = $this->responseFactory
                ->createResponse(304)
                ->withHeader('ETag', $etag)
                ->withHeader('Cache-Control', $cacheControl);

            $response = self::attachCustomHeaders($response, $headers, ['content-type', 'etag', 'cache-control']);
            $response = VaryHeader::merge($response, ['Authorization', 'Accept']);

            return $this->attachCorrelationId($response, $request);
        }

        $response = $this->responseFactory
            ->createResponse(200)
            ->withHeader('Content-Type', self::JSON_API_CONTENT_TYPE)
            ->withHeader('ETag', $etag)
            ->withHeader('Cache-Control', $cacheControl)
            ->withBody($this->streamFactory->createStream($encoded));

        $response = self::attachCustomHeaders($response, $headers, ['content-type', 'etag', 'cache-control']);
        $response = VaryHeader::merge($response, ['Authorization', 'Accept']);

        return $this->attachCorrelationId($response, $request);
    }

    /**
     * @param array<string, string> $headers
     */
    public function jsonApi(
        JsonApiDocument $document,
        ServerRequestInterface $request,
        int $status = 200,
        array $headers = [],
    ): ResponseInterface {
        if (!$this->isAnonymousRequest($request) && !self::hasHeaderIgnoreCase($headers, 'cache-control')) {
            $headers['Cache-Control'] = self::AUTHENTICATED_CACHE_CONTROL;
        }

        return $this->json(
            payload: $document->toArray(),
            request: $request,
            status: $status,
            contentType: self::JSON_API_CONTENT_TYPE,
            headers: $headers,
        );
    }

    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, string> $headers
     */
    public function json(
        array $payload,
        ServerRequestInterface $request,
        int $status = 200,
        string $contentType = self::JSON_CONTENT_TYPE,
        array $headers = [],
    ): ResponseInterface {
        $encoded = json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        $response = $this->responseFactory
            ->createResponse($status)
            ->withHeader('Content-Type', $contentType)
            ->withBody($this->streamFactory->createStream($encoded));

        foreach ($headers as $name => $value) {
            if (strtolower($name) === 'content-type') {
                continue;
            }

            $response = $response->withHeader($name, $value);
        }

        return $this->attachCorrelationId($response, $request);
    }

    public function fromThrowable(Throwable $exception, ServerRequestInterface $request): ResponseInterface
    {
        $response = $this->mapThrowableToResponse($exception, $request);
        $status = $response->getStatusCode();

        if ($status >= 500) {
            $this->logUnhandledAdapterException($exception, $request, $status);
        }

        return $this->attachCorrelationId($response, $request);
    }

    public function createExecutionContext(
        ServerRequestInterface $request,
        bool $mutating,
        bool $dryRun = false,
    ): ExecutionContext {
        $actor = $this->resolveActor($request);
        $correlationId = $this->resolveCorrelationId($request) ?? self::generateCorrelationId();

        $idempotencyKey = null;
        if ($mutating) {
            $rawKey = trim($request->getHeaderLine(self::IDEMPOTENCY_KEY_HEADER));
            if ($rawKey !== '') {
                $idempotencyKey = $rawKey;
            }
        }

        return new ExecutionContext(
            actor: $actor,
            correlationId: $correlationId,
            dryRun: $mutating && $dryRun,
            idempotencyKey: $idempotencyKey,
        );
    }

    public function resolveActor(ServerRequestInterface $request): ActorInterface
    {
        $actor = $request->getAttribute(self::ACTOR_ATTRIBUTE);
        if (!$actor instanceof ActorInterface) {
            throw new HttpException(
                statusCode: 401,
                message: 'Authentication required.',
                headers: ['WWW-Authenticate' => 'Bearer'],
            );
        }

        return $actor;
    }

    public function requireRouteParam(ServerRequestInterface $request, string $name): string
    {
        $value = $this->optionalRouteParam($request, $name);
        if ($value === null) {
            throw new RouteNotFoundException(sprintf('Missing required route parameter "%s".', $name));
        }

        return $value;
    }

    public function optionalRouteParam(ServerRequestInterface $request, string $name): ?string
    {
        $params = $request->getAttribute(HttpKernel::ROUTE_PARAMS_ATTRIBUTE);
        if (!is_array($params)) {
            return null;
        }

        $value = $params[$name] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    public function queryParams(ServerRequestInterface $request): array
    {
        $normalized = [];
        foreach ($request->getQueryParams() as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function decodeJsonBody(ServerRequestInterface $request): array
    {
        return $this->decodeJsonString((string) $request->getBody());
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function decodeJsonString(string $raw): array
    {
        if (trim($raw) === '') {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError('', 'Request body must be a non-empty JSON object.', 'json'),
                ]),
            );
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError('', sprintf('Invalid JSON request body: %s', $e->getMessage()), 'json'),
                ]),
                previous: $e,
            );
        }

        if (!is_array($decoded) || !str_starts_with(ltrim($raw), '{')) {
            throw ValidationException::fromResult(
                ValidationResult::invalid([
                    new ValidationError('', 'Request body must decode to a JSON object.', 'type'),
                ]),
            );
        }

        /** @var array<string, mixed> $result */
        $result = [];
        foreach ($decoded as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    public function notFound(string $detail, ServerRequestInterface $request): ResponseInterface
    {
        $problem = new ProblemDetails(
            type: self::NOT_FOUND_TYPE,
            title: 'Not Found',
            status: 404,
            detail: $detail,
            instance: self::resolveInstance($request),
        );

        return $this->attachCorrelationId(
            $this->problemDetailsResponder->createResponse($problem),
            $request,
        );
    }

    private function logUnhandledAdapterException(
        Throwable $exception,
        ServerRequestInterface $request,
        int $status,
    ): void {
        $logger = $this->loggerFactory?->channel(self::LOG_CHANNEL);
        if ($logger === null) {
            return;
        }

        $context = [
            'exception' => $exception,
            'status' => $status,
            'http_method' => $request->getMethod(),
            'http_path' => $request->getUri()->getPath(),
        ];

        $route = $request->getAttribute(HttpKernel::ROUTE_ATTRIBUTE);
        if ($route instanceof Route) {
            $context['route'] = $route->name;
        }

        $entityType = $this->optionalRouteParam($request, 'entity_type');
        if ($entityType !== null) {
            $context['entity_type'] = $entityType;
        }

        $bundle = $this->optionalRouteParam($request, 'bundle');
        if ($bundle !== null) {
            $context['bundle'] = $bundle;
        }

        $entityId = $this->optionalRouteParam($request, 'id');
        if ($entityId !== null) {
            $context['entity_id'] = $entityId;
        }

        $configName = $this->optionalRouteParam($request, 'name');
        if ($configName !== null) {
            $context['config_name'] = $configName;
        }

        $logger->error('Unhandled exception in API adapter.', $context);
    }

    private function mapThrowableToResponse(Throwable $exception, ServerRequestInterface $request): ResponseInterface
    {
        if (
            $exception instanceof HttpException
            && $exception->statusCode() === 401
        ) {
            $problem = new ProblemDetails(
                type: self::UNAUTHORIZED_TYPE,
                title: 'Unauthorized',
                status: 401,
                detail: $exception->getMessage() !== '' ? $exception->getMessage() : 'Authentication required.',
                instance: self::resolveInstance($request),
            );

            return $this->problemDetailsResponder->createResponse($problem, $exception->headers());
        }

        if (
            $exception instanceof HttpException
            || $exception instanceof ValidationException
            || $exception instanceof AuthorizationException
        ) {
            return $this->problemDetailsResponder->respond($exception, $request);
        }

        if ($exception instanceof EntityNotFoundException || $exception instanceof SnapshotNotFoundException) {
            $problem = new ProblemDetails(
                type: self::NOT_FOUND_TYPE,
                title: 'Not Found',
                status: 404,
                detail: $exception->getMessage() !== '' ? $exception->getMessage() : 'Resource not found.',
                instance: self::resolveInstance($request),
            );

            return $this->problemDetailsResponder->createResponse($problem);
        }

        if ($exception instanceof ConfigValidationException) {
            return $this->problemDetailsResponder->respond(
                ValidationException::fromResult($exception->validationResult(), $exception->getMessage(), previous: $exception),
                $request,
            );
        }

        if ($exception instanceof InvalidConfigNameException) {
            return $this->problemDetailsResponder->respond(
                ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('name', $exception->getMessage(), 'pattern')]),
                    $exception->getMessage(),
                    previous: $exception,
                ),
                $request,
            );
        }

        if ($exception instanceof InvalidWorkflowTransitionException) {
            return $this->problemDetailsResponder->respond(
                ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('state', $exception->getMessage(), 'transition')]),
                    $exception->getMessage(),
                    previous: $exception,
                ),
                $request,
            );
        }

        if ($exception instanceof SchemaConflictException || $exception instanceof EntityReferencedException) {
            return $this->problemDetailsResponder->respond(
                new HttpException(409, $exception->getMessage(), previous: $exception),
                $request,
            );
        }

        if ($exception instanceof EntityException) {
            if ($exception->getPrevious() !== null) {
                return $this->problemDetailsResponder->respond($exception, $request);
            }

            if (preg_match('/\AEntity ".*" already exists\.\z/', $exception->getMessage()) === 1) {
                return $this->problemDetailsResponder->respond(
                    new HttpException(409, $exception->getMessage(), previous: $exception),
                    $request,
                );
            }

            return $this->problemDetailsResponder->respond(
                ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('', $exception->getMessage(), 'entity')]),
                    $exception->getMessage(),
                    previous: $exception,
                ),
                $request,
            );
        }

        if ($exception instanceof ConfigException) {
            if ($exception->getPrevious() !== null || self::isStorageIoConfigException($exception)) {
                return $this->problemDetailsResponder->respond($exception, $request);
            }

            return $this->problemDetailsResponder->respond(
                ValidationException::fromResult(
                    ValidationResult::invalid([new ValidationError('', $exception->getMessage(), 'config')]),
                    $exception->getMessage(),
                    previous: $exception,
                ),
                $request,
            );
        }

        return $this->problemDetailsResponder->respond($exception, $request);
    }

    private function attachCorrelationId(ResponseInterface $response, ServerRequestInterface $request): ResponseInterface
    {
        if ($response->getHeaderLine(HttpKernel::CORRELATION_ID_HEADER) !== '') {
            return $response;
        }

        $correlationId = $this->resolveCorrelationId($request);
        if ($correlationId === null) {
            return $response;
        }

        return $response->withHeader(HttpKernel::CORRELATION_ID_HEADER, $correlationId);
    }

    private function resolveCorrelationId(ServerRequestInterface $request): ?string
    {
        $attr = $request->getAttribute(HttpKernel::CORRELATION_ID_ATTRIBUTE);
        if (is_string($attr) && trim($attr) !== '') {
            return trim($attr);
        }

        $header = trim($request->getHeaderLine(HttpKernel::CORRELATION_ID_HEADER));

        return $header !== '' ? $header : null;
    }

    private static function resolveInstance(ServerRequestInterface $request): ?string
    {
        $path = $request->getUri()->getPath();

        return $path !== '' ? $path : null;
    }

    /**
     * @param array<string, string> $headers
     * @param list<string> $excludedLowerNames
     */
    private static function attachCustomHeaders(
        ResponseInterface $response,
        array $headers,
        array $excludedLowerNames,
    ): ResponseInterface {
        foreach ($headers as $name => $value) {
            if (in_array(strtolower($name), $excludedLowerNames, true)) {
                continue;
            }

            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function hasHeaderIgnoreCase(array $headers, string $lowerHeaderName): bool
    {
        foreach (array_keys($headers) as $name) {
            if (strtolower($name) === $lowerHeaderName) {
                return true;
            }
        }

        return false;
    }

    private static function isStorageIoConfigException(ConfigException $exception): bool
    {
        return str_starts_with($exception->getMessage(), 'Failed to ');
    }

    private static function matchesIfNoneMatch(ServerRequestInterface $request, string $etag): bool
    {
        $headerLines = $request->getHeader('If-None-Match');
        if ($headerLines === []) {
            return false;
        }

        $normalizedTarget = self::stripWeakEtagPrefix($etag);

        foreach ($headerLines as $line) {
            if (trim($line) === '*') {
                return true;
            }

            if (preg_match_all('/(?:W\/)?"[^"]*"/', $line, $matches) <= 0) {
                continue;
            }

            foreach ($matches[0] as $candidate) {
                if (self::stripWeakEtagPrefix($candidate) === $normalizedTarget) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function stripWeakEtagPrefix(string $etag): string
    {
        return str_starts_with($etag, 'W/') ? substr($etag, 2) : $etag;
    }

    private static function generateCorrelationId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
