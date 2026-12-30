<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

use Semitexa\Core\Queue\HandlerExecution;

/**
 * Stores handler→payload+resource mappings discovered at boot time.
 * Provides handler lookup by payload and resource class for route execution.
 *
 * Populated during AttributeDiscovery::initialize(), sealed after boot.
 * Readonly for the worker's lifetime — safe to share across coroutines.
 */
final class HandlerRegistry
{
    /** @var array<string, list<array{class: string, payload?: string, resource?: string, execution: string, transport: ?string, queue: ?string, priority: int, maxRetries?: int, retryDelay?: int}>> key: payload . "\0" . resource */
    private array $handlersByPayloadAndResource = [];

    /** @var array<string, array{class: string, payload?: string, resource?: string, execution: string, transport: ?string, queue: ?string, priority: int}> className => handler metadata */
    private array $handlersByClass = [];

    /**
     * findHandlers() results, key: request . "\0" . response. Lookup runs on every
     * request and is a pure function of the pair once boot has registered
     * everything; register() clears it. Concurrent coroutines can only ever
     * write the same value for a key, so sharing it is safe.
     *
     * @var array<string, list<array{class: string, execution: string, transport: ?string, queue: ?string, priority: int, maxRetries?: int, retryDelay?: int}>>
     */
    private array $lookupMemo = [];

    /**
     * Register a handler mapping. Called during boot only.
     *
     * @param array{class: string, payload?: string, resource?: string, execution: string, transport: ?string, queue: ?string, priority: int, maxRetries?: int, retryDelay?: int} $handlerMeta
     */
    public function register(string $payloadClass, string $resourceClass, array $handlerMeta): void
    {
        // Async meant "through a queue" until 2026-10: a handler that still
        // names one now runs in process, and the queue goes unused.
        if ($handlerMeta['execution'] === HandlerExecution::Async->value
            && (($handlerMeta['transport'] ?? null) !== null || ($handlerMeta['queue'] ?? null) !== null || ($handlerMeta['maxRetries'] ?? 0) > 0 || ($handlerMeta['retryDelay'] ?? 0) > 0)) {
            BootDiagnostics::current()->invalidUsage('HandlerRegistry', "Handler {$handlerMeta['class']} is Async with a transport, queue or retries, "
                . 'which apply only to Queued: Async runs in the process that served the request. '
                . 'For a worker, set execution: HandlerExecution::Queued.');
        }
        // A queue named on a Sync handler (no execution given, or a word the
        // enum does not know, which also reads as Sync) is never used: the
        // handler runs in the request, and nothing said so.
        if ($handlerMeta['execution'] === HandlerExecution::Sync->value
            && (($handlerMeta['transport'] ?? null) !== null || ($handlerMeta['queue'] ?? null) !== null)) {
            BootDiagnostics::current()->invalidUsage('HandlerRegistry', "Handler {$handlerMeta['class']} names a transport or queue but runs Sync, in the request: "
                . 'set execution: HandlerExecution::Queued for a worker.');
        }
        $key = $payloadClass . "\0" . $resourceClass;
        $this->handlersByPayloadAndResource[$key][] = $handlerMeta;
        $this->handlersByClass[$handlerMeta['class']] = $handlerMeta;
        $this->lookupMemo = [];
    }

    /**
     * Find handlers matching a request class and response class.
     * Matches via subclass hierarchy (responseClass may be a subclass of the handler's resource).
     *
     * In the order they are taken: the highest priority first. Equal ones stay by their pair of payload and resource,
     * the pair registered first before the next, and within it as they were registered.
     *
     * @return list<array{class: string, execution: string, transport: ?string, queue: ?string, priority: int, maxRetries?: int, retryDelay?: int}>
     */
    public function findHandlers(string $requestClass, ?string $responseClass): array
    {
        if ($responseClass === null) {
            return [];
        }

        $memoKey = $requestClass . "\0" . $responseClass;
        if (isset($this->lookupMemo[$memoKey])) {
            return $this->lookupMemo[$memoKey];
        }

        $found = [];
        foreach ($this->handlersByPayloadAndResource as $key => $handlers) {
            $parts = explode("\0", $key, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $payload = $parts[0];
            $resource = $parts[1];

            if ($resource !== $responseClass && !is_subclass_of($responseClass, $resource)) {
                continue;
            }
            if ($requestClass !== $payload && !is_subclass_of($requestClass, $payload)) {
                continue;
            }

            foreach ($handlers as $meta) {
                $found[] = $meta;
            }
        }

        usort($found, static fn (array $a, array $b): int => $b['priority'] <=> $a['priority']);

        return $this->lookupMemo[$memoKey] = $found;
    }

    /**
     * Get all registered handler class names.
     *
     * @return list<string>
     */
    public function getHandlerClassNames(): array
    {
        return array_keys($this->handlersByClass);
    }

    /**
     * Get handler metadata by class name.
     *
     * @return array{class: string, payload?: string, resource?: string, execution: string, transport: ?string, queue: ?string, priority: int}|null
     */
    public function getHandlerByClass(string $className): ?array
    {
        return $this->handlersByClass[$className] ?? null;
    }

    /**
     * The app's own handlers of this payload, and none of a package's.
     *
     * @return list<string>
     */
    public function ownHandlersOf(string $payloadClass): array
    {
        $own = [];
        foreach ($this->handlersByPayloadAndResource as $key => $handlers) {
            if (explode("\0", $key, 2)[0] === $payloadClass) {
                array_push($own, ...array_column($handlers, 'class'));
            }
        }

        return array_values(array_filter($own, static fn (string $handler): bool => (new SourceOrigin())->isProjectClass($handler, 'handler')));
    }

    /**
     * The payload classes handlers name that must each have a route of their
     * own. A handler bound to an abstract base or an interface serves every
     * route extending it (findHandlers() matches by is_subclass_of) — a
     * package's generic feed handler, say — and a project with no such route
     * yet is not misconfigured, so those are left out.
     *
     * @return list<string>
     */
    public function concretePayloadClasses(): array
    {
        return array_values(array_filter(
            $this->payloadClasses(),
            static fn (string $class): bool => !interface_exists($class)
                && !(class_exists($class) && (new \ReflectionClass($class))->isAbstract()),
        ));
    }

    /**
     * Every distinct payload class some handler claims to handle.
     *
     * Discovery uses this for its boot guard: a handler naming a payload that no
     * route ever produced is a wiring mistake that would otherwise surface as a
     * silently dead endpoint. Answering it here keeps the composite key format
     * private to this class — the caller no longer has to know that the map is
     * keyed by "payload\0resource".
     *
     * @return list<string>
     */
    public function payloadClasses(): array
    {
        $payloads = [];
        foreach (array_keys($this->handlersByPayloadAndResource) as $key) {
            $parts = explode("\0", $key, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $payloads[$parts[0]] = true;
        }

        return array_keys($payloads);
    }
}
