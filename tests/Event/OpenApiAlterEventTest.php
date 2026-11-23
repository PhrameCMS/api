<?php

declare(strict_types=1);

namespace PhrameCms\Api\Tests\Event;

use PhrameCms\Api\Event\OpenApiAlterEvent;
use PhrameCms\Core\Event\AlterEvent;
use PhrameCms\Core\Event\EventDispatcher;
use PhrameCms\Core\Event\ListenerProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\StoppableEventInterface;

final class OpenApiAlterEventTest extends TestCase
{
    public function testExtendsAlterEventAndSupportsSequentialSpecAlteration(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        $provider->addListener(OpenApiAlterEvent::class, static function (OpenApiAlterEvent $event): void {
            /** @var array<string, mixed> $paths */
            $paths = is_array($event->spec['paths'] ?? null) ? $event->spec['paths'] : [];
            $paths['/api/v1/content/node/article'] = [
                'get' => ['summary' => 'List articles'],
            ];
            $event->spec['paths'] = $paths;
        }, 100);

        $provider->addListener(OpenApiAlterEvent::class, static function (OpenApiAlterEvent $event): void {
            /** @var array<string, mixed> $components */
            $components = is_array($event->spec['components'] ?? null) ? $event->spec['components'] : [];
            /** @var array<string, mixed> $schemas */
            $schemas = is_array($components['schemas'] ?? null) ? $components['schemas'] : [];
            $schemas['ArticleAttributes'] = [
                'type' => 'object',
                'properties' => ['title' => ['type' => 'string']],
            ];
            $components['schemas'] = $schemas;
            $event->spec['components'] = $components;
        }, 50);

        $event = new OpenApiAlterEvent([
            'openapi' => '3.1.0',
            'info' => ['title' => 'PhrameCMS API', 'version' => '0.1.0'],
            'paths' => [],
        ]);

        self::assertInstanceOf(AlterEvent::class, $event);
        self::assertInstanceOf(StoppableEventInterface::class, $event);
        self::assertFalse($event->isPropagationStopped());

        $dispatched = $dispatcher->dispatch($event);

        self::assertSame($event, $dispatched);
        self::assertSame([
            'openapi' => '3.1.0',
            'info' => ['title' => 'PhrameCMS API', 'version' => '0.1.0'],
            'paths' => [
                '/api/v1/content/node/article' => [
                    'get' => ['summary' => 'List articles'],
                ],
            ],
            'components' => [
                'schemas' => [
                    'ArticleAttributes' => [
                        'type' => 'object',
                        'properties' => ['title' => ['type' => 'string']],
                    ],
                ],
            ],
        ], $dispatched->spec);
    }

    public function testStopPropagationHaltsSubsequentOpenApiAlterListeners(): void
    {
        $provider = new ListenerProvider();
        $dispatcher = new EventDispatcher($provider);

        /** @var list<string> $visited */
        $visited = [];

        $provider->addListener(OpenApiAlterEvent::class, static function (OpenApiAlterEvent $event) use (&$visited): void {
            $visited[] = 'high';
            $event->spec['x-altered-by'] = 'high';
            $event->stopPropagation();
        }, 100);

        $provider->addListener(OpenApiAlterEvent::class, static function (OpenApiAlterEvent $event) use (&$visited): void {
            $visited[] = 'low';
            $event->spec['x-altered-by'] = 'low';
        }, 10);

        $event = new OpenApiAlterEvent();
        $dispatcher->dispatch($event);

        self::assertTrue($event->isPropagationStopped());
        self::assertSame(['high'], $visited);
        self::assertSame(['x-altered-by' => 'high'], $event->spec);
    }
}
