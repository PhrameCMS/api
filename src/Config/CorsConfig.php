<?php

declare(strict_types=1);

namespace PhrameCms\Api\Config;

use PhrameCms\Config\Exception\ConfigValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;

final readonly class CorsConfig
{
    public const string CONFIG_KEY = 'api.cors';

    /** @var list<string> */
    public const array DEFAULT_ALLOWED_ORIGINS = [];

    /** @var list<string> */
    public const array DEFAULT_ALLOWED_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /** @var list<string> */
    public const array DEFAULT_ALLOWED_HEADERS = [
        'Authorization',
        'Content-Type',
        'Accept',
        'If-None-Match',
        'X-Correlation-Id',
    ];

    /** @var list<string> */
    public const array DEFAULT_EXPOSED_HEADERS = [
        'ETag',
        'X-Correlation-Id',
    ];

    public const bool DEFAULT_ALLOW_CREDENTIALS = false;
    public const int DEFAULT_MAX_AGE = 600;
    public const int MAX_MAX_AGE = 86400;

    /** @var list<string> */
    public const array ALLOWED_HTTP_METHODS = [
        'GET',
        'HEAD',
        'OPTIONS',
        'POST',
        'PUT',
        'PATCH',
        'DELETE',
    ];

    public const string STRICT_ORIGIN_JSON_SCHEMA_PATTERN = '^https?://([A-Za-z0-9-]+(\\.[A-Za-z0-9-]+)*|\\[[0-9A-Fa-f:]+\\])(:[0-9]{1,5})?$';
    public const string ORIGIN_JSON_SCHEMA_PATTERN = '^(\\*|https?://([A-Za-z0-9-]+(\\.[A-Za-z0-9-]+)*|\\[[0-9A-Fa-f:]+\\])(:[0-9]{1,5})?)$';
    public const string HEADER_NAME_JSON_SCHEMA_PATTERN = '^[A-Za-z0-9-]+$';
    public const string ORIGIN_PATTERN = '/\A(\*|https?:\/\/([A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*|\[[0-9A-Fa-f:]+\])(:[0-9]{1,5})?)\z/';
    public const string HEADER_NAME_PATTERN = '/\A[A-Za-z0-9-]+\z/';

    /** @var list<string> */
    private const array KNOWN_KEYS = [
        'allowed_origins',
        'allowed_methods',
        'allowed_headers',
        'exposed_headers',
        'allow_credentials',
        'max_age',
    ];

    /**
     * @param list<string> $allowedOrigins
     * @param list<string> $allowedMethods
     * @param list<string> $allowedHeaders
     * @param list<string> $exposedHeaders
     *
     * @throws ConfigValidationException
     */
    public function __construct(
        public array $allowedOrigins = self::DEFAULT_ALLOWED_ORIGINS,
        public array $allowedMethods = self::DEFAULT_ALLOWED_METHODS,
        public array $allowedHeaders = self::DEFAULT_ALLOWED_HEADERS,
        public array $exposedHeaders = self::DEFAULT_EXPOSED_HEADERS,
        public bool $allowCredentials = self::DEFAULT_ALLOW_CREDENTIALS,
        public int $maxAge = self::DEFAULT_MAX_AGE,
    ) {
        $result = self::validateArray([
            'allowed_origins' => $allowedOrigins,
            'allowed_methods' => $allowedMethods,
            'allowed_headers' => $allowedHeaders,
            'exposed_headers' => $exposedHeaders,
            'allow_credentials' => $allowCredentials,
            'max_age' => $maxAge,
        ]);

        if (!$result->isValid()) {
            throw ConfigValidationException::fromResult(self::CONFIG_KEY, $result);
        }
    }

    public static function disabled(): self
    {
        return new self();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @throws ConfigValidationException
     */
    public static function fromArray(array $data): self
    {
        if (!self::hasKnownKeysAndScalarShape($data)) {
            $result = self::validateArray($data);
            throw ConfigValidationException::fromResult(self::CONFIG_KEY, $result);
        }

        /** @var list<string> $allowedOrigins */
        $allowedOrigins = $data['allowed_origins'] ?? self::DEFAULT_ALLOWED_ORIGINS;
        /** @var list<string> $allowedMethods */
        $allowedMethods = $data['allowed_methods'] ?? self::DEFAULT_ALLOWED_METHODS;
        /** @var list<string> $allowedHeaders */
        $allowedHeaders = $data['allowed_headers'] ?? self::DEFAULT_ALLOWED_HEADERS;
        /** @var list<string> $exposedHeaders */
        $exposedHeaders = $data['exposed_headers'] ?? self::DEFAULT_EXPOSED_HEADERS;
        /** @var bool $allowCredentials */
        $allowCredentials = $data['allow_credentials'] ?? self::DEFAULT_ALLOW_CREDENTIALS;
        /** @var int $maxAge */
        $maxAge = $data['max_age'] ?? self::DEFAULT_MAX_AGE;

        return new self(
            allowedOrigins: $allowedOrigins,
            allowedMethods: $allowedMethods,
            allowedHeaders: $allowedHeaders,
            exposedHeaders: $exposedHeaders,
            allowCredentials: $allowCredentials,
            maxAge: $maxAge,
        );
    }

    /**
     * Fast structural pre-check so `fromArray()` delegates full validation to `__construct()` exactly once.
     *
     * @param array<array-key, mixed> $data
     */
    private static function hasKnownKeysAndScalarShape(array $data): bool
    {
        foreach (array_keys($data) as $key) {
            if (!in_array((string) $key, self::KNOWN_KEYS, true)) {
                return false;
            }
        }

        foreach (['allowed_origins', 'allowed_methods', 'allowed_headers', 'exposed_headers'] as $listKey) {
            if (!array_key_exists($listKey, $data)) {
                continue;
            }

            $list = $data[$listKey];
            if (!is_array($list) || !array_is_list($list)) {
                return false;
            }

            foreach ($list as $item) {
                if (!is_string($item)) {
                    return false;
                }
            }
        }

        if (array_key_exists('allow_credentials', $data) && !is_bool($data['allow_credentials'])) {
            return false;
        }

        if (array_key_exists('max_age', $data) && !is_int($data['max_age'])) {
            return false;
        }

        return true;
    }

    /**
     * Validates a raw `api.cors` configuration payload including cross-field security invariants.
     *
     * @param array<array-key, mixed> $data
     */
    public static function validateArray(array $data): ValidationResult
    {
        /** @var list<ValidationError> $errors */
        $errors = [];

        foreach (array_keys($data) as $key) {
            $keyName = (string) $key;
            if (!in_array($keyName, self::KNOWN_KEYS, true)) {
                $errors[] = new ValidationError(
                    path: '/' . $keyName,
                    message: sprintf('Additional property "%s" is not allowed.', $keyName),
                    keyword: 'additionalProperties',
                );
            }
        }

        $hasWildcardOrigin = false;
        if (array_key_exists('allowed_origins', $data)) {
            $origins = $data['allowed_origins'];
            if (!is_array($origins) || !array_is_list($origins)) {
                $errors[] = new ValidationError('/allowed_origins', 'Property "allowed_origins" must be a list of origin strings.', 'type');
            } else {
                foreach ($origins as $index => $origin) {
                    if (!is_string($origin) || preg_match(self::ORIGIN_PATTERN, $origin) !== 1) {
                        $errors[] = new ValidationError(
                            sprintf('/allowed_origins/%d', $index),
                            'Each allowed origin must be "*" or a valid http(s)://host[:port] origin without a path.',
                            'pattern',
                        );
                        continue;
                    }

                    if ($origin === '*') {
                        $hasWildcardOrigin = true;
                    }
                }
            }
        }

        if (array_key_exists('allowed_methods', $data)) {
            $methods = $data['allowed_methods'];
            if (!is_array($methods) || !array_is_list($methods)) {
                $errors[] = new ValidationError('/allowed_methods', 'Property "allowed_methods" must be a list of HTTP methods.', 'type');
            } else {
                foreach ($methods as $index => $method) {
                    if (!is_string($method) || !in_array($method, self::ALLOWED_HTTP_METHODS, true)) {
                        $errors[] = new ValidationError(
                            sprintf('/allowed_methods/%d', $index),
                            sprintf('Allowed method must be one of: %s.', implode(', ', self::ALLOWED_HTTP_METHODS)),
                            'enum',
                        );
                    }
                }
            }
        }

        foreach (['allowed_headers', 'exposed_headers'] as $headerListKey) {
            if (!array_key_exists($headerListKey, $data)) {
                continue;
            }

            $headers = $data[$headerListKey];
            if (!is_array($headers) || !array_is_list($headers)) {
                $errors[] = new ValidationError(
                    '/' . $headerListKey,
                    sprintf('Property "%s" must be a list of HTTP header names.', $headerListKey),
                    'type',
                );
                continue;
            }

            foreach ($headers as $index => $header) {
                if (!is_string($header) || preg_match(self::HEADER_NAME_PATTERN, $header) !== 1) {
                    $errors[] = new ValidationError(
                        sprintf('/%s/%d', $headerListKey, $index),
                        'HTTP header name must be a non-empty token containing only ASCII letters, digits, or hyphens.',
                        'pattern',
                    );
                }
            }
        }

        $allowCredentials = self::DEFAULT_ALLOW_CREDENTIALS;
        if (array_key_exists('allow_credentials', $data)) {
            if (!is_bool($data['allow_credentials'])) {
                $errors[] = new ValidationError('/allow_credentials', 'Property "allow_credentials" must be a boolean.', 'type');
            } else {
                $allowCredentials = $data['allow_credentials'];
            }
        }

        if ($allowCredentials && $hasWildcardOrigin) {
            $errors[] = new ValidationError(
                '/allow_credentials',
                'Wildcard "*" in "allowed_origins" cannot be combined with "allow_credentials": true.',
                'cors',
            );
        }

        if (array_key_exists('max_age', $data)) {
            $maxAge = $data['max_age'];
            if (!is_int($maxAge)) {
                $errors[] = new ValidationError('/max_age', 'Property "max_age" must be an integer.', 'type');
            } elseif ($maxAge < 0 || $maxAge > self::MAX_MAX_AGE) {
                $errors[] = new ValidationError(
                    '/max_age',
                    sprintf('Property "max_age" must be between 0 and %d.', self::MAX_MAX_AGE),
                    'range',
                );
            }
        }

        return $errors === [] ? ValidationResult::valid() : ValidationResult::invalid($errors);
    }

    public function isEnabled(): bool
    {
        return $this->allowedOrigins !== [];
    }

    /**
     * Resolves the `Access-Control-Allow-Origin` header value for the given request origin, or null if disallowed.
     */
    public function matchOrigin(string $origin): ?string
    {
        if ($origin === '') {
            return null;
        }

        if (in_array($origin, $this->allowedOrigins, true)) {
            return $origin;
        }

        if (!$this->allowCredentials && in_array('*', $this->allowedOrigins, true)) {
            return '*';
        }

        return null;
    }
}
