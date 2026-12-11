<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http;

use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Http\Support\ApiResponder;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use stdClass;
use Throwable;

final readonly class OpenApiController
{
    private const array OBJECT_MAP_KEYS = [
        'paths',
        'schemas',
        'securitySchemes',
        'properties',
        'headers',
        'content',
        'responses',
        'variables',
    ];

    public function __construct(
        private OpenApiGeneratorInterface $openApiGenerator,
        private ApiResponder $responder,
        private bool $publicOpenApi = true,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        try {
            if (!$this->publicOpenApi) {
                $this->responder->resolveActor($request);
            }

            $spec = $this->openApiGenerator->generate();
            $normalized = $this->normalizeEmptyObjectMaps($spec);

            return $this->responder->json(
                payload: $normalized,
                request: $request,
                status: 200,
                headers: $this->publicOpenApi ? [] : ['Cache-Control' => ApiResponder::AUTHENTICATED_CACHE_CONTROL],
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
    private function normalizeEmptyObjectMaps(array $data): array
    {
        foreach ($data as $key => $value) {
            if (!is_array($value)) {
                continue;
            }

            if ($key === 'security' && array_is_list($value)) {
                $normalizedSecurity = [];
                foreach ($value as $requirement) {
                    $normalizedSecurity[] = $requirement === [] ? new stdClass() : $requirement;
                }
                $data[$key] = $normalizedSecurity;
            } elseif ($value === [] && is_string($key) && in_array($key, self::OBJECT_MAP_KEYS, true)) {
                $data[$key] = new stdClass();
            } else {
                $data[$key] = $this->normalizeEmptyObjectMaps($value);
            }
        }

        return $data;
    }
}
