<?php

declare(strict_types=1);

namespace PhrameCms\Api\Routing;

use PhrameCms\Api\Http\ConfigController;
use PhrameCms\Api\Http\ContentController;
use PhrameCms\Api\Http\OpenApiController;
use PhrameCms\Api\Http\SchemaController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Api\Support\TypedContainer;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final readonly class ApiRouteProvider implements RouteProviderInterface
{
    public function __construct(
        private ContainerInterface $container,
        private bool $publicOpenApi = true,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        /** @var array<string, array{name: string, methods: list<string>}> $preflightByPath */
        $preflightByPath = [];
        $register = static function (Route $route, string $preflightName) use ($routes, &$preflightByPath): void {
            $routes->add($route);

            $entry = $preflightByPath[$route->path] ?? ['name' => $preflightName, 'methods' => []];
            $entry['methods'] = [...$entry['methods'], ...$route->methods];
            $preflightByPath[$route->path] = $entry;
        };

        $register(new Route(
            name: 'api.content.list',
            methods: ['GET'],
            path: '/api/v1/content/{entity_type}/{bundle}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ContentController::class)->list($request),
            meta: ['optional_auth' => true],
        ), 'api.cors.preflight.content_collection');
        $register(new Route(
            name: 'api.content.create',
            methods: ['POST'],
            path: '/api/v1/content/{entity_type}/{bundle}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ContentController::class)->create($request),
        ), 'api.cors.preflight.content_collection');
        $register(new Route(
            name: 'api.content.get',
            methods: ['GET'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ContentController::class)->get($request),
            meta: ['optional_auth' => true],
        ), 'api.cors.preflight.content_item');
        $register(new Route(
            name: 'api.content.update',
            methods: ['PATCH'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ContentController::class)->update($request),
        ), 'api.cors.preflight.content_item');
        $register(new Route(
            name: 'api.content.delete',
            methods: ['DELETE'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ContentController::class)->delete($request),
        ), 'api.cors.preflight.content_item');
        $register(new Route(
            name: 'api.content.revisions',
            methods: ['GET'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}/revisions',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ContentController::class)->revisions($request),
        ), 'api.cors.preflight.content_revisions');
        $register(new Route(
            name: 'api.content.transition',
            methods: ['POST'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}/transitions',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ContentController::class)->transition($request),
        ), 'api.cors.preflight.content_transitions');

        $register(new Route(
            name: 'api.config.list',
            methods: ['GET'],
            path: '/api/v1/config',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ConfigController::class)->list($request),
        ), 'api.cors.preflight.config_list');
        $register(new Route(
            name: 'api.config.diff',
            methods: ['GET'],
            path: '/api/v1/config/diff',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ConfigController::class)->diff($request),
        ), 'api.cors.preflight.config_diff');
        $register(new Route(
            name: 'api.config.get',
            methods: ['GET'],
            path: '/api/v1/config/{name}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ConfigController::class)->get($request),
        ), 'api.cors.preflight.config_item');
        $register(new Route(
            name: 'api.config.set',
            methods: ['PUT'],
            path: '/api/v1/config/{name}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ConfigController::class)->set($request),
        ), 'api.cors.preflight.config_item');
        $register(new Route(
            name: 'api.config.delete',
            methods: ['DELETE'],
            path: '/api/v1/config/{name}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ConfigController::class)->delete($request),
        ), 'api.cors.preflight.config_item');

        $register(new Route(
            name: 'api.schema.index',
            methods: ['GET'],
            path: '/api/v1/schema',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, SchemaController::class)->index($request),
        ), 'api.cors.preflight.schema_index');
        $register(new Route(
            name: 'api.schema.entity_type',
            methods: ['GET'],
            path: '/api/v1/schema/entities/{entity_type}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, SchemaController::class)->index($request),
        ), 'api.cors.preflight.schema_entity_type');
        $register(new Route(
            name: 'api.schema.bundle',
            methods: ['GET'],
            path: '/api/v1/schema/entities/{entity_type}/{bundle}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, SchemaController::class)->show($request),
        ), 'api.cors.preflight.schema_bundle');

        $register(new Route(
            name: 'api.openapi',
            methods: ['GET'],
            path: '/api/v1/openapi.json',
            handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, OpenApiController::class)->show($request),
            meta: $this->publicOpenApi ? ['public' => true] : [],
        ), 'api.cors.preflight.openapi');

        foreach ($preflightByPath as $path => $preflight) {
            $allowedMethods = $preflight['methods'];
            $routes->add(new Route(
                name: $preflight['name'],
                methods: ['OPTIONS'],
                path: $path,
                handler: fn(ServerRequestInterface $request): ResponseInterface => TypedContainer::resolve($this->container, ApiResponder::class)->fromThrowable(
                    MethodNotAllowedException::forRequest('OPTIONS', $request->getUri()->getPath(), $allowedMethods),
                    $request,
                ),
            ));
        }
    }
}
