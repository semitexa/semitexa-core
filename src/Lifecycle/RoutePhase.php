<?php

declare(strict_types=1);

namespace Semitexa\Core\Lifecycle;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Auth\AuthBootstrapperInterface;
use Semitexa\Core\Container\RequestScopedContainer;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Discovery\HandlerRegistry;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\Environment;
use Semitexa\Core\Error\ErrorRouteDispatcher;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\RouteType;
use Semitexa\Core\Pipeline\RouteExecutor;
use Semitexa\Core\Request;
use Semitexa\Core\Exception\RoutingException;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Log\FallbackErrorLogger;
use Semitexa\Core\Server\ShadowHosts;
use Semitexa\Core\Server\ShadowResponses;

/**
 * @internal Matches the request to a route and executes it.
 */
final class RoutePhase
{
    /** Route name for custom 404 page */
    public const ROUTE_NAME_401 = ErrorRouteDispatcher::ROUTE_NAME_401;
    public const ROUTE_NAME_404 = ErrorRouteDispatcher::ROUTE_NAME_404;
    public const ROUTE_NAME_500 = ErrorRouteDispatcher::ROUTE_NAME_500;

    private readonly RouteRegistry $routeRegistry;
    private readonly ErrorRouteDispatcher $errorRouteDispatcher;

    public function __construct(
        private readonly ContainerInterface $container,
        private readonly RequestScopedContainer $requestScopedContainer,
        private readonly ?AuthBootstrapperInterface $authBootstrapper,
        private readonly Environment $environment,
    ) {
        /** @var RouteRegistry $routeRegistry */
        $routeRegistry = $this->container->get(RouteRegistry::class);
        $this->routeRegistry = $routeRegistry;
        $this->errorRouteDispatcher = new ErrorRouteDispatcher(
            $routeRegistry,
            $this->requestScopedContainer,
            $this->container,
            $this->authBootstrapper,
            $this->environment,
        );
    }

    public function execute(RequestLifecycleContext $context): HttpResponse
    {
        $routingPath = $context->getRoutingPath();
        // A locale prefix is stripped for MATCHING, so it must be stripped for
        // EXECUTION too. Path parameters are hydrated by re-matching the route
        // pattern against the request's own path (PayloadHydrator), and that
        // pattern never carries the prefix — so a request that still says
        // /uk/listing/{id} matches no pattern and every parameter arrives null.
        // Rebuilding the request on the routing path keeps the two in step, and
        // the untouched $server keeps the original URI available to anything
        // that needs to know which locale the visitor actually asked for.
        $request = $context->request->withPath($routingPath);

        /** @var HandlerRegistry|null $handlerRegistry */
        $handlerRegistry = $this->container->has(HandlerRegistry::class)
            ? $this->container->get(HandlerRegistry::class)
            : null;

        $route = $this->routeRegistry->findRouteTyped($routingPath, $request->getMethod(), $handlerRegistry);

        if ($route) {
            return $this->handleRoute($route, $request);
        }

        // Try alternate root path normalization ('/' vs '')
        if ($routingPath === '/' || $routingPath === '') {
            $altPath = $routingPath === '/' ? '' : '/';
            $route = $this->routeRegistry->findRouteTyped($altPath, $request->getMethod(), $handlerRegistry);
            if ($route) {
                return $this->handleRoute($route, $request);
            }
        }

        $allowed = $this->routeRegistry->allowedMethods($routingPath);
        if ($allowed !== []) {
            return $this->getMethodNotAllowedResponse($request, $allowed);
        }

        return $this->getNotFoundResponse($request);
    }

    /**
     * A request on a shadow host (tk-shadow-host-gate): only a route opted in
     * with #[ServedOnShadowHosts] for this host runs; anything else, a wrong
     * method and OPTIONS included, is the plain 404, with no Allow and no
     * contract probe. A failure is the plain 404, 429 or 500, never the
     * framework's error pages.
     */
    public function executeShadow(RequestLifecycleContext $context, string $host): HttpResponse
    {
        $request = $context->request->withPath($context->getRoutingPath());
        if ($request->getMethod() === 'OPTIONS') {
            return ShadowResponses::status(404, $host);
        }
        $handlerRegistry = $this->container->has(HandlerRegistry::class) ? $this->container->get(HandlerRegistry::class) : null;
        $route = $this->routeRegistry->findRouteTyped($context->getRoutingPath(), $request->getMethod(), $handlerRegistry instanceof HandlerRegistry ? $handlerRegistry : null);
        if ($route === null || $route->type !== RouteType::HttpRequest->value || !ShadowHosts::routeAnswersOn($route->requestClass, $host)) {
            return ShadowResponses::status(404, $host);
        }

        try {
            return ShadowResponses::neutralIfFramework(
                (new RouteExecutor($this->requestScopedContainer, $this->container, $this->authBootstrapper))->execute($route, $request),
                $host,
            );
        } catch (\Semitexa\Core\Exception\NotFoundException) {
            return ShadowResponses::status(404, $host);
        } catch (\Semitexa\Core\Exception\RateLimitException $e) {
            return ShadowResponses::status(429, $host, ['Retry-After' => (string) $e->getRetryAfter()]);
        } catch (\Throwable $e) {
            FallbackErrorLogger::log('Shadow host request failed', [
                'host' => $host,
                'path' => $request->getPath(),
                'message' => $e->getMessage(),
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);

            return ShadowResponses::status(500, $host);
        }
    }

    private function handleRoute(DiscoveredRoute $route, Request $request): HttpResponse
    {
        try {
            if ($route->type === RouteType::HttpRequest->value) {
                $executor = new RouteExecutor(
                    $this->requestScopedContainer,
                    $this->container,
                    $this->authBootstrapper
                );
                return $executor->execute($route, $request);
            }

            throw new RoutingException('Unknown route type: ' . $route->type);
        } catch (\Throwable $e) {
            return $this->handleRouteException($e, $route, $request);
        }
    }

    /**
     * @param DiscoveredRoute|null $route
     */
    private function handleRouteException(\Throwable $e, ?DiscoveredRoute $route, Request $request): HttpResponse
    {
        $logger = $this->container->has(\Semitexa\Core\Log\LoggerInterface::class)
            ? $this->container->get(\Semitexa\Core\Log\LoggerInterface::class)
            : null;

        if ($e instanceof \Semitexa\Core\Exception\NotFoundException) {
            if ($logger instanceof \Semitexa\Core\Log\LoggerInterface) {
                $logger->debug('Route not found', ['path' => $request->getPath(), 'message' => $e->getMessage()]);
            }

            $response = $this->errorRouteDispatcher->dispatchThrowable($e, $request, $route?->toArray());
            if ($response !== null) {
                return $response;
            }
            return HttpResponse::notFound($e->getMessage() ?: 'The requested resource was not found');
        }

        if ($logger instanceof \Semitexa\Core\Log\LoggerInterface) {
            $context = [
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ];
            if ($this->environment->appDebug) {
                $context['trace'] = $e->getTraceAsString();
            }
            $logger->error($e->getMessage(), $context);
        } else {
            FallbackErrorLogger::log('Critical error', [
                'message' => $e->getMessage(),
                'exception' => $e::class,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
        }

        $response = $this->errorRouteDispatcher->dispatchThrowable($e, $request, $route?->toArray());
        if ($response !== null) {
            return $response;
        }

        return \Semitexa\Core\Http\ErrorRenderer::render($e, $request, $this->environment->appDebug);
    }

    /**
     * The path exists but not for this method: 405 with the Allow header
     * (RFC 9110 §15.5.6), rather than a 404 that says the resource is not there.
     *
     * @param list<string> $allowed
     */
    private function getMethodNotAllowedResponse(Request $request, array $allowed): HttpResponse
    {
        $response = $this->errorRouteDispatcher->dispatchStatus(HttpStatus::MethodNotAllowed->value, $request)
            ?? HttpResponse::text('Method Not Allowed', HttpStatus::MethodNotAllowed->value);

        return $response->withHeaders(['Allow' => implode(', ', $allowed)]);
    }

    private function getNotFoundResponse(Request $request): HttpResponse
    {
        $response = $this->errorRouteDispatcher->dispatchStatus(404, $request);
        if ($response !== null) {
            return $response;
        }
        return HttpResponse::notFound('The requested resource was not found');
    }

    /**
     * @param array<string, mixed>|null $currentRoute
     */
    public function renderErrorThrowable(\Throwable $throwable, Request $request, ?array $currentRoute = null): ?HttpResponse
    {
        return $this->errorRouteDispatcher->dispatchThrowable($throwable, $request, $currentRoute);
    }

    /**
     * @param array<string, mixed>|null $currentRoute
     */
    public function renderErrorStatus(int $statusCode, Request $request, ?array $currentRoute = null): ?HttpResponse
    {
        return $this->errorRouteDispatcher->dispatchStatus($statusCode, $request, $currentRoute);
    }
}
