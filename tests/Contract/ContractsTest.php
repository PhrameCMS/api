<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Contract;

use PhrameCms\Api\Contract\OpenApiGeneratorInterface;
use PhrameCms\Api\Contract\QueryParserInterface;
use PhrameCms\Api\Contract\ResourceSerializerInterface;
use PhrameCms\Api\Document\JsonApiDocument;
use PhrameCms\Api\Document\ResourceObject;
use PhrameCms\Api\Query\ApiQuery;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class ContractsTest extends TestCase
{
    public function testContractInterfacesAndMethodSignaturesExist(): void
    {
        $queryParser = new ReflectionClass(QueryParserInterface::class);
        self::assertTrue($queryParser->isInterface());
        self::assertTrue($queryParser->hasMethod('parse'));
        self::assertSame(
            ApiQuery::class,
            (string) $queryParser->getMethod('parse')->getReturnType(),
        );

        $serializer = new ReflectionClass(ResourceSerializerInterface::class);
        self::assertTrue($serializer->isInterface());
        self::assertTrue($serializer->hasMethod('serializeEntity'));
        self::assertTrue($serializer->hasMethod('serializeCollection'));
        self::assertSame(
            ResourceObject::class,
            (string) $serializer->getMethod('serializeEntity')->getReturnType(),
        );
        self::assertSame(
            JsonApiDocument::class,
            (string) $serializer->getMethod('serializeCollection')->getReturnType(),
        );

        $openApi = new ReflectionClass(OpenApiGeneratorInterface::class);
        self::assertTrue($openApi->isInterface());
        self::assertTrue($openApi->hasMethod('generate'));
        self::assertSame(
            'array',
            (string) $openApi->getMethod('generate')->getReturnType(),
        );
    }
}
