<?php

declare(strict_types=1);

namespace PhrameCms\Api\Config;

use PhrameCms\Config\Contract\ConfigSchemaProviderInterface;
use PhrameCms\Core\Schema\ValidationResult;

final readonly class CorsConfigSchemaProvider implements ConfigSchemaProviderInterface
{
    public const string CONFIG_KEY = CorsConfig::CONFIG_KEY;

    public function prefix(): string
    {
        return self::CONFIG_KEY;
    }

    public function schema(): array
    {
        return [
            '$schema' => 'https://json-schema.org/draft/2020-12/schema',
            'title' => 'API CORS Configuration',
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'allowed_origins' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'pattern' => CorsConfig::ORIGIN_JSON_SCHEMA_PATTERN,
                    ],
                ],
                'allowed_methods' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'enum' => CorsConfig::ALLOWED_HTTP_METHODS,
                    ],
                ],
                'allowed_headers' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'pattern' => CorsConfig::HEADER_NAME_JSON_SCHEMA_PATTERN,
                    ],
                ],
                'exposed_headers' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'string',
                        'minLength' => 1,
                        'pattern' => CorsConfig::HEADER_NAME_JSON_SCHEMA_PATTERN,
                    ],
                ],
                'allow_credentials' => [
                    'type' => 'boolean',
                ],
                'max_age' => [
                    'type' => 'integer',
                    'minimum' => 0,
                    'maximum' => CorsConfig::MAX_MAX_AGE,
                ],
            ],
            'allOf' => [
                [
                    'if' => [
                        'properties' => [
                            'allow_credentials' => ['const' => true],
                        ],
                        'required' => ['allow_credentials'],
                    ],
                    'then' => [
                        'properties' => [
                            'allowed_origins' => [
                                'items' => [
                                    'type' => 'string',
                                    'pattern' => CorsConfig::STRICT_ORIGIN_JSON_SCHEMA_PATTERN,
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Validates an `api.cors` payload against all schema constraints and cross-field security rules.
     *
     * @param array<array-key, mixed> $data
     */
    public function validate(array $data): ValidationResult
    {
        return CorsConfig::validateArray($data);
    }
}
