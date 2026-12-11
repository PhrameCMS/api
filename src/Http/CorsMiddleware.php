<?php

declare(strict_types=1);

namespace PhrameCms\Api\Http;

use PhrameCms\Api\Config\CorsConfig;
use PhrameCms\Api\Http\Support\VaryHeader;
use PhrameCms\Config\ConfigManager;
use PhrameCms\Config\Exception\ConfigValidationException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class CorsMiddleware implements MiddlewareInterface
{
    public const int MIDDLEWARE_PRIORITY = 200;
    public const string API_PATH_PREFIX = '/api/v1/';

    private ?CorsConfig $staticConfig;

    /**
     * @param CorsConfig|array<string, mixed>|null $config
     *
     * @throws ConfigValidationException When an invalid static CORS configuration is provided
     */
    public function __construct(
        private ResponseFactoryInterface $responseFactory,
        private ?ConfigManager $configManager = null,
        CorsConfig|array|null $config = null,
    ) {
        if (is_array($config)) {
            $this->staticConfig = CorsConfig::fromArray($config);
        } else {
            $this->staticConfig = $config;
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $path = $request->getUri()->getPath();
        if (!str_starts_with($path, self::API_PATH_PREFIX)) {
            return $handler->handle($request);
        }

        $config = $this->resolveConfig();
        if (!$config->isEnabled()) {
            return $handler->handle($request);
        }

        $originHeaders = $request->getHeader('Origin');
        if (count($originHeaders) !== 1) {
            return VaryHeader::merge($handler->handle($request), ['Origin']);
        }

        $allowedOrigin = $config->matchOrigin(trim($originHeaders[0]));
        if ($allowedOrigin === null) {
            return VaryHeader::merge($handler->handle($request), ['Origin']);
        }

        if (
            strtoupper($request->getMethod()) === 'OPTIONS'
            && trim($request->getHeaderLine('Access-Control-Request-Method')) !== ''
        ) {
            return $this->createPreflightResponse($config, $allowedOrigin);
        }

        $response = $handler->handle($request);

        return $this->attachCorsHeaders($response, $config, $allowedOrigin);
    }

    private function resolveConfig(): CorsConfig
    {
        if ($this->staticConfig !== null) {
            return $this->staticConfig;
        }

        if ($this->configManager === null) {
            return CorsConfig::disabled();
        }

        $raw = $this->configManager->get(CorsConfig::CONFIG_KEY);
        if ($raw === null) {
            return CorsConfig::disabled();
        }

        try {
            return CorsConfig::fromArray($raw);
        } catch (ConfigValidationException) {
            // Fail closed when stored configuration violates CORS invariants (e.g. '*' + allow_credentials).
            return CorsConfig::disabled();
        }
    }

    private function createPreflightResponse(CorsConfig $config, string $allowedOrigin): ResponseInterface
    {
        $response = $this->responseFactory
            ->createResponse(204)
            ->withHeader('Access-Control-Allow-Origin', $allowedOrigin)
            ->withHeader('Access-Control-Max-Age', (string) $config->maxAge);

        if ($config->allowedMethods !== []) {
            $response = $response->withHeader('Access-Control-Allow-Methods', implode(', ', $config->allowedMethods));
        }

        if ($config->allowedHeaders !== []) {
            $response = $response->withHeader('Access-Control-Allow-Headers', implode(', ', $config->allowedHeaders));
        }

        if ($config->allowCredentials) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        return VaryHeader::merge($response, ['Origin']);
    }

    private function attachCorsHeaders(
        ResponseInterface $response,
        CorsConfig $config,
        string $allowedOrigin,
    ): ResponseInterface {
        $response = $response->withHeader('Access-Control-Allow-Origin', $allowedOrigin);

        if ($config->exposedHeaders !== []) {
            $response = $response->withHeader('Access-Control-Expose-Headers', implode(', ', $config->exposedHeaders));
        }

        if ($config->allowCredentials) {
            $response = $response->withHeader('Access-Control-Allow-Credentials', 'true');
        }

        return VaryHeader::merge($response, ['Origin']);
    }
}
