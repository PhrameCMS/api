<?php

declare(strict_types=1);

namespace PhrameCms\Api\Support;

use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * Shared internal PSR-11 typed service resolver.
 *
 * @internal
 */
final readonly class TypedContainer
{
    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    public static function resolve(ContainerInterface $container, string $type): object
    {
        $service = $container->get($type);

        if (!$service instanceof $type) {
            throw new RuntimeException(sprintf(
                'Service "%s" must be an instance of %s, got %s.',
                $type,
                $type,
                get_debug_type($service),
            ));
        }

        return $service;
    }
}
