<?php

declare(strict_types=1);

namespace PhrameCms\Api\Routing;

use PhrameCms\Api\Http\ConfigController;
use PhrameCms\Api\Http\ContentController;
use PhrameCms\Api\Http\OpenApiController;
use PhrameCms\Api\Http\SchemaController;
use PhrameCms\Api\Http\Support\ApiResponder;
use PhrameCms\Routing\Contract\RouteProviderInterface;
use PhrameCms\Routing\Exception\MethodNotAllowedException;
use PhrameCms\Routing\Route;
use PhrameCms\Routing\RouteCollection;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final readonly class ApiRouteProvider implements RouteProviderInterface
{
    public function __construct(
        private ContainerInterface $container,
        private bool $publicOpenApi = true,
    ) {}

    public function registerRoutes(RouteCollection $routes): void
    {
        $routes->add(new Route(
            name: 'api.content.list',
            methods: ['GET'],
            path: '/api/v1/content/{entity_type}/{bundle}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentController::class)->list($request),
            meta: ['optional_auth' => true],
        ));
        $routes->add(new Route(
            name: 'api.content.create',
            methods: ['POST'],
            path: '/api/v1/content/{entity_type}/{bundle}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentController::class)->create($request),
        ));
        $routes->add(new Route(
            name: 'api.content.get',
            methods: ['GET'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentController::class)->get($request),
            meta: ['optional_auth' => true],
        ));
        $routes->add(new Route(
            name: 'api.content.update',
            methods: ['PATCH'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentController::class)->update($request),
        ));
        $routes->add(new Route(
            name: 'api.content.delete',
            methods: ['DELETE'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentController::class)->delete($request),
        ));
        $routes->add(new Route(
            name: 'api.content.revisions',
            methods: ['GET'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}/revisions',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentController::class)->revisions($request),
        ));
        $routes->add(new Route(
            name: 'api.content.transition',
            methods: ['POST'],
            path: '/api/v1/content/{entity_type}/{bundle}/{id}/transitions',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ContentController::class)->transition($request),
        ));

        $routes->add(new Route(
            name: 'api.config.list',
            methods: ['GET'],
            path: '/api/v1/config',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigController::class)->list($request),
        ));
        $routes->add(new Route(
            name: 'api.config.diff',
            methods: ['GET'],
            path: '/api/v1/config/diff',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigController::class)->diff($request),
        ));
        $routes->add(new Route(
            name: 'api.config.get',
            methods: ['GET'],
            path: '/api/v1/config/{name}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigController::class)->get($request),
        ));
        $routes->add(new Route(
            name: 'api.config.set',
            methods: ['PUT'],
            path: '/api/v1/config/{name}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigController::class)->set($request),
        ));
        $routes->add(new Route(
            name: 'api.config.delete',
            methods: ['DELETE'],
            path: '/api/v1/config/{name}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ConfigController::class)->delete($request),
        ));

        $routes->add(new Route(
            name: 'api.schema.index',
            methods: ['GET'],
            path: '/api/v1/schema',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaController::class)->index($request),
        ));
        $routes->add(new Route(
            name: 'api.schema.entity_type',
            methods: ['GET'],
            path: '/api/v1/schema/entities/{entity_type}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaController::class)->index($request),
        ));
        $routes->add(new Route(
            name: 'api.schema.bundle',
            methods: ['GET'],
            path: '/api/v1/schema/entities/{entity_type}/{bundle}',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(SchemaController::class)->show($request),
        ));

        $routes->add(new Route(
            name: 'api.openapi',
            methods: ['GET'],
            path: '/api/v1/openapi.json',
            handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(OpenApiController::class)->show($request),
            meta: $this->publicOpenApi ? ['public' => true] : [],
        ));

        $preflightRoutes = [
            'api.cors.preflight.content_collection' => ['/api/v1/content/{entity_type}/{bundle}', ['GET', 'POST']],
            'api.cors.preflight.content_item' => ['/api/v1/content/{entity_type}/{bundle}/{id}', ['GET', 'PATCH', 'DELETE']],
            'api.cors.preflight.content_revisions' => ['/api/v1/content/{entity_type}/{bundle}/{id}/revisions', ['GET']],
            'api.cors.preflight.content_transitions' => ['/api/v1/content/{entity_type}/{bundle}/{id}/transitions', ['POST']],
            'api.cors.preflight.config_list' => ['/api/v1/config', ['GET']],
            'api.cors.preflight.config_diff' => ['/api/v1/config/diff', ['GET']],
            'api.cors.preflight.config_item' => ['/api/v1/config/{name}', ['GET', 'PUT', 'DELETE']],
            'api.cors.preflight.schema_index' => ['/api/v1/schema', ['GET']],
            'api.cors.preflight.schema_entity_type' => ['/api/v1/schema/entities/{entity_type}', ['GET']],
            'api.cors.preflight.schema_bundle' => ['/api/v1/schema/entities/{entity_type}/{bundle}', ['GET']],
            'api.cors.preflight.openapi' => ['/api/v1/openapi.json', ['GET']],
        ];

        foreach ($preflightRoutes as $routeName => [$path, $allowedMethods]) {
            $routes->add(new Route(
                name: $routeName,
                methods: ['OPTIONS'],
                path: $path,
                handler: fn(ServerRequestInterface $request): ResponseInterface => $this->resolve(ApiResponder::class)->fromThrowable(
                    MethodNotAllowedException::forRequest('OPTIONS', $request->getUri()->getPath(), $allowedMethods),
                    $request,
                ),
            ));
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $type
     *
     * @return T
     */
    private function resolve(string $type): object
    {
        $service = $this->container->get($type);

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
