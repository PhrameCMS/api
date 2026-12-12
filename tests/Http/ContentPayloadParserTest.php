<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Http;

use PhrameCms\Api\Http\Support\ContentPayloadParser;
use PhrameCms\Core\Exception\ValidationException;
use PHPUnit\Framework\TestCase;

final class ContentPayloadParserTest extends TestCase
{
    public function testCreatePayloadAcceptsEmptyObjectsAndTopLevelStateAlongsideJsonApiData(): void
    {
        // Empty JSON:API objects ({} decoded as []) MUST be accepted (kills requireObject list/empty mutations)
        $emptyData = ContentPayloadParser::parseCreatePayload(
            ['data' => []],
            'node',
            'article',
        );
        self::assertSame(['fields' => [], 'state' => null, 'log_message' => null, 'id' => null], $emptyData);

        $emptyAttrsAndRels = ContentPayloadParser::parseCreatePayload(
            [
                'data' => [
                    'type' => 'node--article',
                    'attributes' => [],
                    'relationships' => [],
                ],
                'state' => 'published',
                'meta' => ['logMessage' => 'Created with camelCase logMessage'],
            ],
            'node',
            'article',
        );
        self::assertSame([
            'fields' => [],
            'state' => 'published',
            'log_message' => 'Created with camelCase logMessage',
            'id' => null,
        ], $emptyAttrsAndRels);

        // attributes.state takes precedence over top-level state and is stripped from fields
        $attrStateWins = ContentPayloadParser::parseCreatePayload(
            [
                'data' => [
                    'id' => 'art_custom',
                    'attributes' => ['title' => 'Hello', 'state' => 'in_review'],
                ],
                'state' => 'draft',
                'log_message' => 'Top-level log message',
            ],
            'node',
            'article',
        );
        self::assertSame([
            'fields' => ['title' => 'Hello'],
            'state' => 'in_review',
            'log_message' => 'Top-level log message',
            'id' => 'art_custom',
        ], $attrStateWins);

        // Flat payload with empty fields object {} succeeds
        $emptyFlat = ContentPayloadParser::parseCreatePayload(
            ['fields' => [], 'state' => 'draft', 'id' => 'art_flat'],
            'node',
            'article',
        );
        self::assertSame([
            'fields' => [],
            'state' => 'draft',
            'log_message' => null,
            'id' => 'art_flat',
        ], $emptyFlat);
    }

    public function testUpdateAndTransitionPayloadsAcceptValidEmptyObjectsAndLogMessageVariants(): void
    {
        $emptyUpdateData = ContentPayloadParser::parseUpdatePayload(
            ['data' => ['type' => 'node--article', 'id' => 'art_1', 'attributes' => [], 'relationships' => []]],
            'node',
            'article',
            'art_1',
        );
        self::assertSame(['fields' => [], 'log_message' => null], $emptyUpdateData);

        $emptyUpdateFlat = ContentPayloadParser::parseUpdatePayload(
            ['fields' => [], 'meta' => ['log_message' => 'Snake log']],
            'node',
            'article',
            'art_1',
        );
        self::assertSame(['fields' => [], 'log_message' => 'Snake log'], $emptyUpdateFlat);

        $transitionFromAttrLog = ContentPayloadParser::parseTransitionPayload(
            [
                'data' => [
                    'type' => 'node--article',
                    'id' => 'art_1',
                    'attributes' => [
                        'state' => 'published',
                        'log_message' => 'Published via attributes',
                    ],
                ],
            ],
            'node',
            'article',
            'art_1',
        );
        self::assertSame(['state' => 'published', 'log_message' => 'Published via attributes'], $transitionFromAttrLog);

        $transitionFlat = ContentPayloadParser::parseTransitionPayload(
            ['state' => 'archived', 'log_message' => 'Archived flat'],
            'node',
            'article',
            'art_1',
        );
        self::assertSame(['state' => 'archived', 'log_message' => 'Archived flat'], $transitionFlat);
    }

    public function testRejectsEmptyEnvelopesWithStructuredRequiredErrors(): void
    {
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload([], 'node', 'article'),
            '',
            'required',
        );

        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseUpdatePayload([], 'node', 'article', 'art_1'),
            '',
            'required',
        );

        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseTransitionPayload([], 'node', 'article', 'art_1'),
            'state',
            'required',
        );

        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseTransitionPayload(['data' => []], 'node', 'article', 'art_1'),
            'data.attributes.state',
            'required',
        );
    }

    public function testRejectsNonObjectAndListShapesInRequireObjectWithExactPathAndKeyword(): void
    {
        $invalidObjects = [
            'scalar string' => 'not-an-object',
            'scalar int' => 42,
            'null' => null,
            'non-empty list' => ['a', 'b'],
        ];

        foreach ($invalidObjects as $label => $badValue) {
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => $badValue], 'node', 'article'),
                'data',
                'type',
                'create data: ' . $label,
            );
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => ['attributes' => $badValue]], 'node', 'article'),
                'data.attributes',
                'type',
                'create data.attributes: ' . $label,
            );
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => ['relationships' => $badValue]], 'node', 'article'),
                'data.relationships',
                'type',
                'create data.relationships: ' . $label,
            );
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseCreatePayload(['fields' => $badValue], 'node', 'article'),
                'fields',
                'type',
                'create fields: ' . $label,
            );

            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseUpdatePayload(['data' => $badValue], 'node', 'article', 'art_1'),
                'data',
                'type',
                'update data: ' . $label,
            );
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseUpdatePayload(['data' => ['attributes' => $badValue]], 'node', 'article', 'art_1'),
                'data.attributes',
                'type',
                'update data.attributes: ' . $label,
            );
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseUpdatePayload(['data' => ['relationships' => $badValue]], 'node', 'article', 'art_1'),
                'data.relationships',
                'type',
                'update data.relationships: ' . $label,
            );
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseUpdatePayload(['fields' => $badValue], 'node', 'article', 'art_1'),
                'fields',
                'type',
                'update fields: ' . $label,
            );

            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseTransitionPayload(['data' => $badValue], 'node', 'article', 'art_1'),
                'data',
                'type',
                'transition data: ' . $label,
            );
            $this->assertValidationError(
                static fn(): array => ContentPayloadParser::parseTransitionPayload(['data' => ['attributes' => $badValue]], 'node', 'article', 'art_1'),
                'data.attributes',
                'type',
                'transition data.attributes: ' . $label,
            );
        }
    }

    public function testRejectsNonStringMetadataTypeIdAndMalformedRelationships(): void
    {
        // Non-string state / id / log_message variants
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => ['attributes' => ['state' => 123]]], 'node', 'article'),
            'data.attributes.state',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => [], 'state' => ['draft']], 'node', 'article'),
            'state',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['fields' => [], 'state' => false], 'node', 'article'),
            'state',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => ['id' => 99]], 'node', 'article'),
            'data.id',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['fields' => [], 'id' => 99], 'node', 'article'),
            'id',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['fields' => [], 'log_message' => 99], 'node', 'article'),
            'log_message',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['fields' => [], 'meta' => ['log_message' => ['bad']]], 'node', 'article'),
            'meta.log_message',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['fields' => [], 'meta' => ['logMessage' => 123]], 'node', 'article'),
            'meta.logMessage',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => ['type' => 123]], 'node', 'article'),
            'data.type',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(['data' => ['type' => 'node--page']], 'node', 'article'),
            'data.type',
            'const',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseUpdatePayload(['data' => ['id' => 123]], 'node', 'article', 'art_1'),
            'data.id',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseUpdatePayload(['data' => ['id' => 'art_other']], 'node', 'article', 'art_1'),
            'data.id',
            'const',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseTransitionPayload(
                ['data' => ['attributes' => ['state' => 42]]],
                'node',
                'article',
                'art_1',
            ),
            'data.attributes.state',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseTransitionPayload(
                ['data' => ['attributes' => ['state' => 'published', 'log_message' => 42]]],
                'node',
                'article',
                'art_1',
            ),
            'data.attributes.log_message',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseTransitionPayload(['state' => 42], 'node', 'article', 'art_1'),
            'state',
            'type',
        );

        // Relationship extraction error cases
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(
                ['data' => ['relationships' => ['author' => []]]],
                'node',
                'article',
            ),
            'data.relationships.author',
            'required',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(
                ['data' => ['relationships' => ['author' => ['data' => ['id' => '   ']]]]],
                'node',
                'article',
            ),
            'data.relationships.author.data.id',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(
                ['data' => ['relationships' => ['tags' => ['data' => [['id' => 'tag_1'], ['id' => '']]]]]],
                'node',
                'article',
            ),
            'data.relationships.tags.data.1.id',
            'type',
        );
        $this->assertValidationError(
            static fn(): array => ContentPayloadParser::parseCreatePayload(
                ['data' => ['relationships' => ['author' => ['data' => 'invalid-scalar']]]],
                'node',
                'article',
            ),
            'data.relationships.author.data',
            'type',
        );
    }

    /**
     * @param callable(): mixed $callback
     */
    private function assertValidationError(
        callable $callback,
        string $expectedPath,
        string $expectedKeyword,
        string $context = '',
    ): void {
        try {
            $callback();
            self::fail(sprintf('Expected ValidationException (%s) for path "%s".', $context, $expectedPath));
        } catch (ValidationException $e) {
            $errors = $e->errors();
            self::assertCount(1, $errors, $context);
            self::assertSame($expectedPath, $errors[0]->path, $context);
            self::assertSame($expectedKeyword, $errors[0]->keyword, $context);
        }
    }
}
