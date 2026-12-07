<?php

declare(strict_types=1);

namespace Semitexa\Core;

use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Core\Container\RequestScopedContainer;
use Semitexa\Core\Container\SemitexaContainer;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Event\EventDispatcherInterface;
use Semitexa\Core\Lifecycle\LocalePhase;
use Semitexa\Core\Lifecycle\LifecycleComponentRegistry;
use Semitexa\Core\Lifecycle\PerRequestStateRegistry;
use Semitexa\Core\Lifecycle\RequestLifecycleContext;
use Semitexa\Core\Lifecycle\RoutePhase;
use Semitexa\Core\Lifecycle\SessionPhase;
use Semitexa\Core\Lifecycle\TenancyPhase;
use Semitexa\Core\Tenant\TenantContextStoreInterface;
use Semitexa\Core\Support\CoroutineLocal;

/**
 * Minimal Semitexa Application
 */
class Application
{
    /** @deprecated Use RoutePhase::ROUTE_NAME_404 instead */
    public const ROUTE_NAME_404 = 'error.404';
    /** @deprecated Use RoutePhase::ROUTE_NAME_500 instead */
    public const ROUTE_NAME_500 = 'error.500';

    public Environment $environment {
        get {
            return $this->environment;
        }
    }

    private SemitexaContainer $container {
        get {
            return $this->container;
        }
    }

    public RequestScopedContainer $requestScopedContainer {
        get {
            return $this->requestScopedContainer;
        }
    }

    private TenancyPhase $tenancyPhase;
    private SessionPhase $sessionPhase;
    private LocalePhase $localePhase;
    private RoutePhase $routePhase;

    public function __construct(?SemitexaContainer $container = null)
    {
        $this->container = $container ?? ContainerFactory::get();
        $this->requestScopedContainer = ContainerFactory::createRequestScoped();
        /** @var Environment $environment */
        $environment = $this->container->get(Environment::class);
        $this->environment = $environment;

        /** @var LifecycleComponentRegistry $componentRegistry */
        $componentRegistry = $this->container->get(LifecycleComponentRegistry::class);

        $events = $this->container->has(EventDispatcherInterface::class)
            ? $this->container->get(EventDispatcherInterface::class)
            : null;

        /** @var ClassDiscovery|null $classDiscovery */
        $classDiscovery = $this->container->getOrNull(ClassDiscovery::class);

        $tenancy = $componentRegistry->createTenancyBootstrapper(
            container: $this->container,
            classDiscovery: $classDiscovery,
            events: $events instanceof EventDispatcherInterface ? $events : null,
        );

        $authBootstrapper = $componentRegistry->createAuthBootstrapper(
            container: $this->container,
            requestScopedContainer: $this->requestScopedContainer,
        );

        $localeBootstrapper = $componentRegistry->createLocaleBootstrapper(
            events: $events instanceof EventDispatcherInterface ? $events : null,
            container: $this->container,
        );

        /** @var TenantContextStoreInterface $tenantContextStore */
        $tenantContextStore = $this->container->get(TenantContextStoreInterface::class);

        $this->tenancyPhase = new TenancyPhase($tenancy);
        $this->sessionPhase = new SessionPhase($this->container, $this->requestScopedContainer, $tenantContextStore, $tenancy);
        $this->localePhase = new LocalePhase($this->requestScopedContainer, $localeBootstrapper);
        $this->routePhase = new RoutePhase($this->container, $this->requestScopedContainer, $authBootstrapper, $this->environment);

        $routeRegistry = $this->container->getOrNull(\Semitexa\Core\Discovery\RouteRegistry::class);
        if ($routeRegistry instanceof \Semitexa\Core\Discovery\RouteRegistry) {
            $routeRegistry->setTenantContextProvider(static fn () => $tenantContextStore->get());
        }
    }

    /**
     * A request on a shadow host (tk-shadow-host-gate, ShadowHosts): the
     * tenant is resolved but a tenancy refusal is the plain 404, the session
     * is one no cookie reads or receives, a locale redirect is not followed,
     * and only the routes opted in for the host run. The caller scrubs the
     * response (ShadowResponses::scrub).
     */
    public function handleShadowRequest(Request $request, string $host): HttpResponse
    {
        CoroutineLocal::beginRequest();
        // No error route runs here (ErrorRouteDispatcher asks): the framework's
        // error pages are its fingerprint, and a 401's is a sign-in page.
        \Semitexa\Core\Server\ShadowHosts::enter($host);

        try {
            $context = new RequestLifecycleContext($request);
            $this->tenancyPhase->execute($context);
            if ($context->hasEarlyResponse()) {
                return \Semitexa\Core\Server\ShadowResponses::status(404, $host);
            }
            $this->sessionPhase->executeSessionless($context);
            $this->localePhase->execute($context);
            $context->clearEarlyResponse();

            return $this->sessionPhase->finalize($context, $this->routePhase->executeShadow($context, $host));
        } finally {
            $this->endRequest();
        }
    }

    public function handleRequest(Request $request): HttpResponse
    {
        CoroutineLocal::beginRequest();

        try {
            $context = new RequestLifecycleContext($request);

            // Tenant resolution (can short-circuit)
            $this->tenancyPhase->execute($context);
            if ($context->hasEarlyResponse()) {
                return $context->getEarlyResponse();
            }

            // Session and cookies
            $this->sessionPhase->execute($context);

            // Locale resolution (can redirect)
            $this->localePhase->execute($context);
            if ($context->hasEarlyResponse()) {
                return $this->sessionPhase->finalize($context, $context->getEarlyResponse());
            }

            // Route matching and execution
            $response = $this->routePhase->execute($context);

            return $this->sessionPhase->finalize($context, $response);
        } finally {
            $this->endRequest();
        }
    }

    private function endRequest(): void
    {
        // Reset every registered per-request runtime cache
        // (RbacDecisionCache, CurrentRequestStore, AuthContextStore,
        // any future per-user authorization-decision caches). Runs FIRST
        // so callbacks still have access to request-scoped services if
        // they need them during cleanup.
        PerRequestStateRegistry::resetAll();

        // Dispose the request-scoped container — wipes cached
        // Request / Session / CookieJar / Auth/Tenant/Locale context
        // bindings AND clears the underlying SemitexaContainer's
        // ExecutionContext. Without this, in CLI / queue / test mode
        // (where the same Application instance handles many requests)
        // the previous request's bindings stay observable via
        // requestScopedContainer->get(). In Swoole HTTP mode each
        // request gets a new Application(), so this is redundant
        // there but still safe.
        $this->requestScopedContainer->reset();

        // Coroutine-local CLI fallback wipe — last because it covers
        // generic cross-cutting state that may be touched by any of
        // the above resets.
        CoroutineLocal::endRequest();
    }

    /**
     * @param array{name?: string}|null $currentRoute
     */
    public function renderErrorThrowable(\Throwable $throwable, Request $request, ?array $currentRoute = null): ?HttpResponse
    {
        return $this->routePhase->renderErrorThrowable($throwable, $request, $currentRoute);
    }

    /**
     * @param array{name?: string}|null $currentRoute
     */
    public function renderErrorStatus(int $statusCode, Request $request, ?array $currentRoute = null): ?HttpResponse
    {
        return $this->routePhase->renderErrorStatus($statusCode, $request, $currentRoute);
    }
}
