<?php

declare(strict_types=1);

namespace Semitexa\Core\Event;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Config\EnvValueResolver;
use ReflectionClass;

/**
 * Discovers event listeners from #[AsEventListener(event: EventClass::class)] and indexes by event class.
 */
final class EventListenerRegistry
{
    /** @var array<string, array<array{class: string, event: string, execution: string, transport: mixed, queue: mixed, priority: int, maxRetries?: int, retryDelay?: int}>> */
    private array $listenersByEvent = [];

    private bool $built = false;

    public function __construct(
        private readonly ClassDiscovery $classDiscovery,
        private readonly ModuleRegistry $moduleRegistry,
    ) {}

    /**
     * @return array<array{class: string, event: string, execution: string, transport: mixed, queue: mixed, priority: int, maxRetries?: int, retryDelay?: int}>
     */
    public function getListeners(string $eventClass): array
    {
        $this->ensureBuilt();
        return $this->listenersByEvent[$eventClass] ?? [];
    }

    public function ensureBuilt(): void
    {
        if ($this->built) {
            return;
        }
        $this->classDiscovery->initialize();
        $this->moduleRegistry->initialize();

        $classes = $this->classDiscovery->findClassesWithAttribute(AsEventListener::class);
        $filtered = array_filter(
            $classes,
            fn(string $class) => (str_starts_with($class, 'Semitexa\\') && $this->moduleRegistry->isClassActive($class))
                || self::isProjectEventListeners($class)
        );
        // A project listener outside the listener directories used to be
        // skipped without a word: the event dispatched and nothing ran.
        foreach ($classes as $class) {
            if (str_starts_with($class, 'App\\') && !self::isProjectEventListeners($class)) {
                BootDiagnostics::current()->invalidUsage('EventListenerRegistry', "Listener {$class} is not in a listener directory, so it is not registered: put it in its module's Application/Handler/DomainListener/.");
            }
        }

        foreach ($filtered as $className) {
            try {
                $ref = new ReflectionClass($className);
                $attrs = $ref->getAttributes(AsEventListener::class);
                if ($attrs === []) {
                    continue;
                }
                /** @var AsEventListener $attr */
                $attr = $attrs[0]->newInstance();
                $eventClass = ltrim($attr->event, '\\');
                $execution = $attr->execution;
                $transport = $attr->transport !== null ? EnvValueResolver::resolve($attr->transport) : null;
                $queue = $attr->queue !== null ? EnvValueResolver::resolve($attr->queue) : null;
                $priority = $attr->priority ?? 0;
                $meta = [
                    'class' => $className,
                    'event' => $eventClass,
                    'execution' => $execution->value,
                    'transport' => $transport ?: null,
                    'queue' => $queue ?: null,
                    'priority' => $priority,
                    'maxRetries' => max(0, $attr->maxRetries),
                    'retryDelay' => max(0, $attr->retryDelay),
                ];
                // A queue, transport or retries apply to Queued only: on a Sync or
                // Async listener (in process) they were never used, and nothing said so.
                if ($execution !== EventExecution::Queued && ($meta['transport'] !== null || $meta['queue'] !== null || $meta['maxRetries'] > 0 || $meta['retryDelay'] > 0)) {
                    BootDiagnostics::current()->invalidUsage('EventListenerRegistry', "Listener {$className} is {$execution->name} but names a transport, queue or retries, which apply only to Queued: it runs in process. For a worker, set execution: EventExecution::Queued.");
                }
                if (!isset($this->listenersByEvent[$eventClass])) {
                    $this->listenersByEvent[$eventClass] = [];
                }
                $this->listenersByEvent[$eventClass][] = $meta;
            } catch (\Throwable $e) {
                // A discovered, active event listener that fails to register
                // (reflection, attribute newInstance, or a malformed
                // transport/queue env reference) is a boot-visible defect, not
                // a silent drop: the event still dispatches, so nothing errors
                // at runtime, yet the subscriber (audit, ledger publish, cache
                // invalidation, welcome-email) never fires — undetectable
                // without this signal.
                BootDiagnostics::current()->invalidUsage(
                    'EventListenerRegistry',
                    "failed to register event listener {$className}: " . $e->getMessage(),
                    $e,
                );
                continue;
            }
        }

        foreach ($this->listenersByEvent as $eventClass => $list) {
            // A tie is broken by class name: discovery order follows the class
            // map and the filesystem, so it differed between machines, workers
            // and autoload states, and so did which tied listener ran first.
            usort(
                $this->listenersByEvent[$eventClass],
                static fn (array $a, array $b): int => ($a['priority'] <=> $b['priority']) ?: strcmp($a['class'], $b['class']),
            );
        }
        $this->built = true;
    }

    /**
     * @return string[] All discovered listener class names (across all events).
     */
    public function getAllListenerClasses(): array
    {
        $this->ensureBuilt();
        $classes = [];
        foreach ($this->listenersByEvent as $listeners) {
            foreach ($listeners as $meta) {
                $classes[$meta['class']] = true;
            }
        }
        return array_keys($classes);
    }

    /**
     * Every listener a queue worker runs, across all events.
     *
     * @return list<array{class: string, event: string, execution: string, transport: mixed, queue: mixed, priority: int, maxRetries?: int, retryDelay?: int}>
     */
    public function queuedListeners(): array
    {
        $this->ensureBuilt();
        $queued = [];
        foreach ($this->listenersByEvent as $listeners) {
            foreach ($listeners as $meta) {
                if ($meta['execution'] === EventExecution::Queued->value) {
                    $queued[] = $meta;
                }
            }
        }
        return $queued;
    }

    /**
     * A project listener lives in its module's Application/Handler/DomainListener/,
     * where the module-structure guide and its allowlist put it and where the
     * framework's own packages keep theirs. Event/DomainListener/ is still read
     * for projects that followed the older layout.
     */
    private static function isProjectEventListeners(string $class): bool
    {
        return str_starts_with($class, 'App\\') && (
            str_contains($class, '\\Application\\Handler\\DomainListener\\')
            || str_contains($class, 'Event\\DomainListener\\')
        );
    }
}
