<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http\Support;

use PhrameCms\Core\Exception\ValidationException;
use PhrameCms\Core\Schema\ValidationError;
use PhrameCms\Core\Schema\ValidationResult;

/**
 * Internal parser for JSON:API and flat content mutation payloads.
 *
 * @internal
 */
final readonly class ContentPayloadParser
{
    /**
     * @param array<string, mixed> $body
     *
     * @return array{fields: array<string, mixed>, state: ?string, log_message: ?string, id: ?string}
     */
    public static function parseCreatePayload(array $body, string $entityType, string $bundle): array
    {
        $expectedType = sprintf('%s--%s', $entityType, $bundle);

        if (array_key_exists('data', $body)) {
            $data = self::requireObject($body['data'], 'data');
            self::assertOptionalMatchingType($data, $expectedType, 'data.type');

            $fields = array_key_exists('attributes', $data)
                ? self::requireObject($data['attributes'], 'data.attributes')
                : [];

            if (array_key_exists('relationships', $data)) {
                $relationships = self::requireObject($data['relationships'], 'data.relationships');
                $fields = array_merge($fields, self::extractRelationshipFields($relationships));
            }

            $state = null;
            if (array_key_exists('state', $fields)) {
                $state = self::requireStringValue($fields['state'], 'data.attributes.state');
                unset($fields['state']);
            } elseif (array_key_exists('state', $body)) {
                $state = self::requireStringValue($body['state'], 'state');
            }

            $id = array_key_exists('id', $data) ? self::requireStringValue($data['id'], 'data.id') : null;

            return [
                'fields' => $fields,
                'state' => $state,
                'log_message' => self::extractLogMessage($body),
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

        $fields = self::requireObject($body['fields'], 'fields');
        $state = array_key_exists('state', $body) ? self::requireStringValue($body['state'], 'state') : null;
        $id = array_key_exists('id', $body) ? self::requireStringValue($body['id'], 'id') : null;

        return [
            'fields' => $fields,
            'state' => $state,
            'log_message' => self::extractLogMessage($body),
            'id' => $id,
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{fields: array<string, mixed>, log_message: ?string}
     */
    public static function parseUpdatePayload(array $body, string $entityType, string $bundle, string $id): array
    {
        $expectedType = sprintf('%s--%s', $entityType, $bundle);

        if (array_key_exists('data', $body)) {
            $data = self::requireObject($body['data'], 'data');
            self::assertOptionalMatchingType($data, $expectedType, 'data.type');
            self::assertOptionalMatchingId($data, $id, 'data.id');

            $fields = array_key_exists('attributes', $data)
                ? self::requireObject($data['attributes'], 'data.attributes')
                : [];

            if (array_key_exists('relationships', $data)) {
                $relationships = self::requireObject($data['relationships'], 'data.relationships');
                $fields = array_merge($fields, self::extractRelationshipFields($relationships));
            }

            return [
                'fields' => $fields,
                'log_message' => self::extractLogMessage($body),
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
            'fields' => self::requireObject($body['fields'], 'fields'),
            'log_message' => self::extractLogMessage($body),
        ];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{state: string, log_message: ?string}
     */
    public static function parseTransitionPayload(array $body, string $entityType, string $bundle, string $id): array
    {
        $expectedType = sprintf('%s--%s', $entityType, $bundle);

        if (array_key_exists('data', $body)) {
            $data = self::requireObject($body['data'], 'data');
            self::assertOptionalMatchingType($data, $expectedType, 'data.type');
            self::assertOptionalMatchingId($data, $id, 'data.id');

            $attributes = array_key_exists('attributes', $data)
                ? self::requireObject($data['attributes'], 'data.attributes')
                : [];

            if (!array_key_exists('state', $attributes)) {
                throw ValidationException::fromResult(
                    ValidationResult::invalid([
                        new ValidationError('data.attributes.state', 'Target workflow state is required.', 'required'),
                    ]),
                );
            }

            $logMessage = array_key_exists('log_message', $attributes)
                ? self::requireStringValue($attributes['log_message'], 'data.attributes.log_message')
                : self::extractLogMessage($body);

            return [
                'state' => self::requireStringValue($attributes['state'], 'data.attributes.state'),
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
            'state' => self::requireStringValue($body['state'], 'state'),
            'log_message' => self::extractLogMessage($body),
        ];
    }

    /**
     * @param array<string, mixed> $relationships
     *
     * @return array<string, mixed>
     */
    private static function extractRelationshipFields(array $relationships): array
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
    private static function extractLogMessage(array $body): ?string
    {
        if (array_key_exists('log_message', $body)) {
            return self::requireStringValue($body['log_message'], 'log_message');
        }

        if (array_key_exists('meta', $body) && is_array($body['meta'])) {
            if (array_key_exists('log_message', $body['meta'])) {
                return self::requireStringValue($body['meta']['log_message'], 'meta.log_message');
            }

            if (array_key_exists('logMessage', $body['meta'])) {
                return self::requireStringValue($body['meta']['logMessage'], 'meta.logMessage');
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function assertOptionalMatchingType(array $data, string $expectedType, string $path): void
    {
        if (!array_key_exists('type', $data)) {
            return;
        }

        $actualType = self::requireStringValue($data['type'], $path);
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
    private static function assertOptionalMatchingId(array $data, string $expectedId, string $path): void
    {
        if (!array_key_exists('id', $data)) {
            return;
        }

        $actualId = self::requireStringValue($data['id'], $path);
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
    private static function requireObject(mixed $value, string $path): array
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

    private static function requireStringValue(mixed $value, string $path): string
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
}
