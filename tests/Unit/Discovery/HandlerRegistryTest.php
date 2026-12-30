<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Discovery\HandlerRegistry;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Tests\Support\StaticState;

/**
 * Direct tests for {@see HandlerRegistry}.
 *
 * Added by ep-slay-attribute-discovery (tk-ad-handler-collector), which deleted
 * the third and last shadow copy inside AttributeDiscovery — a second map with
 * the same composite key, a `findHandlersByPayloadAndResource` whose body was
 * byte-identical to `findHandlers`, and a dual-write the original author had
 * even labelled as such. Like PayloadPartRegistry before it, this class had no
 * tests of its own precisely because the duplicate quietly stood behind it.
 * It is now the only place handler lookup happens.
 */
final class HandlerRegistryTest extends TestCase
{
    #[Test]
    public function nothing_matches_an_empty_registry(): void
    {
        self::assertSame([], (new HandlerRegistry())->findHandlers(BasePayload::class, BaseResource::class));
        self::assertSame([], (new HandlerRegistry())->getHandlerClassNames());
        self::assertSame([], (new HandlerRegistry())->payloadClasses());
    }

    #[Test]
    public function a_null_response_class_can_never_match(): void
    {
        // A route with no resolved resource has nothing for a handler to
        // produce, so matching must short-circuit rather than fall through to
        // the subclass walk.
        $registry = self::registryWith(BasePayload::class, BaseResource::class);

        self::assertSame([], $registry->findHandlers(BasePayload::class, null));
    }

    #[Test]
    public function an_exact_payload_and_resource_pair_matches(): void
    {
        $registry = self::registryWith(BasePayload::class, BaseResource::class);

        $found = $registry->findHandlers(BasePayload::class, BaseResource::class);

        self::assertCount(1, $found);
        self::assertSame('App\\Handler\\H1', $found[0]['class']);
    }

    #[Test]
    public function a_subclassed_resource_matches_a_handler_registered_on_its_base(): void
    {
        // This is the rule that makes module overriding work: a route resolves
        // to the project's LeafResource while the handler was declared against
        // the module's BaseResource.
        $registry = self::registryWith(BasePayload::class, BaseResource::class);

        self::assertCount(1, $registry->findHandlers(BasePayload::class, LeafResource::class));
    }

    #[Test]
    public function a_subclassed_payload_matches_a_handler_registered_on_its_base(): void
    {
        $registry = self::registryWith(BasePayload::class, BaseResource::class);

        self::assertCount(1, $registry->findHandlers(LeafPayload::class, BaseResource::class));
    }

    #[Test]
    public function the_subclass_rule_does_not_run_backwards(): void
    {
        // Registered on the LEAF, queried with the BASE. A base resource is not
        // a leaf, so this must not match — an inverted is_subclass_of here would
        // hand every route the most specific handler in the system.
        $registry = self::registryWith(LeafPayload::class, LeafResource::class);

        self::assertSame([], $registry->findHandlers(BasePayload::class, BaseResource::class));
    }

    #[Test]
    public function an_unrelated_pair_does_not_match(): void
    {
        $registry = self::registryWith(BasePayload::class, BaseResource::class);

        self::assertSame([], $registry->findHandlers(OtherPayload::class, BaseResource::class));
        self::assertSame([], $registry->findHandlers(BasePayload::class, OtherResource::class));
    }

    #[Test]
    public function several_handlers_on_one_pair_are_all_returned(): void
    {
        $registry = new HandlerRegistry();
        $registry->register(BasePayload::class, BaseResource::class, self::meta('App\\Handler\\H1'));
        $registry->register(BasePayload::class, BaseResource::class, self::meta('App\\Handler\\H2'));

        $found = $registry->findHandlers(BasePayload::class, BaseResource::class);

        self::assertSame(['App\\Handler\\H1', 'App\\Handler\\H2'], array_column($found, 'class'));
    }

    /** A project's handler that said -100, to come after the package's own, ran first: what it had set was written over. */
    #[Test]
    public function they_run_by_priority_and_equal_ones_as_they_were_registered(): void
    {
        $registry = new HandlerRegistry();
        foreach (['After' => -100, 'First' => 0, 'Before' => 10, 'Second' => 0] as $class => $priority) {
            $registry->register(BasePayload::class, BaseResource::class, self::meta($class, $priority));
        }
        $registry->register(LeafPayload::class, LeafResource::class, self::meta('OfTheLeaf', 5));

        self::assertSame(['Before', 'First', 'Second', 'After'], array_column($registry->findHandlers(BasePayload::class, BaseResource::class), 'class'));
        self::assertSame(['Before', 'OfTheLeaf', 'First', 'Second', 'After'], array_column($registry->findHandlers(LeafPayload::class, LeafResource::class), 'class'), 'also with those of another pair');
    }

    /** From the attribute to the order: the priority is of use only when discovery hands it on. */
    #[Test]
    public function the_priority_a_handler_gives_is_the_one_it_is_taken_by(): void
    {
        $diagnostics = StaticState::snapshot(BootDiagnostics::class);
        try {
            $discovery = new AttributeDiscovery($this->discoveryOf(LastHandler::class, PlainHandler::class, FirstHandler::class), new ModuleRegistry(), new RouteRegistry());
            // The route its payload would have: discovery refuses a handler whose payload has none.
            (new \ReflectionProperty(AttributeDiscovery::class, 'httpRequests'))->setValue($discovery, [BasePayload::class => []]);
            (new \ReflectionMethod(AttributeDiscovery::class, 'discoverHandlers'))->invoke($discovery, BootDiagnostics::begin());
        } finally {
            StaticState::restore($diagnostics);
        }

        self::assertSame(
            [FirstHandler::class, PlainHandler::class, LastHandler::class],
            array_column($discovery->getHandlerRegistry()->findHandlers(BasePayload::class, BaseResource::class), 'class'),
        );
    }

    #[Test]
    public function handler_metadata_is_retrievable_by_class(): void
    {
        $registry = self::registryWith(BasePayload::class, BaseResource::class);

        self::assertSame('sync', $registry->getHandlerByClass('App\\Handler\\H1')['execution'] ?? null);
        self::assertNull($registry->getHandlerByClass('App\\Handler\\Nope'));
    }

    #[Test]
    public function payload_classes_are_distinct_across_resources(): void
    {
        // The boot guard walks this list. One payload served by three resources
        // must appear once, or the guard reports the same missing route thrice.
        $registry = new HandlerRegistry();
        $registry->register(BasePayload::class, BaseResource::class, self::meta('App\\Handler\\H1'));
        $registry->register(BasePayload::class, LeafResource::class, self::meta('App\\Handler\\H2'));
        $registry->register(OtherPayload::class, OtherResource::class, self::meta('App\\Handler\\H3'));

        $payloads = $registry->payloadClasses();

        sort($payloads);
        self::assertSame([BasePayload::class, OtherPayload::class], $payloads);
    }

    #[Test]
    public function a_repeated_lookup_returns_the_same_handlers_without_walking_the_registry_again(): void
    {
        // Lookup runs on every request, so it must not redo the subclass walk
        // for a pair it has already answered. An unloadable response class
        // makes each walk observable: is_subclass_of() asks the autoloader.
        $registry = self::registryWith(BasePayload::class, BaseResource::class);
        $registry->register(OtherPayload::class, OtherResource::class, self::meta('App\\Handler\\H2'));
        $missing = __NAMESPACE__ . '\\NeverDeclaredResource';
        $autoloadAttempts = 0;
        $counter = static function (string $class) use ($missing, &$autoloadAttempts): void {
            if ($class === $missing) {
                $autoloadAttempts++;
            }
        };
        spl_autoload_register($counter);

        try {
            $first = $registry->findHandlers(BasePayload::class, $missing);
            $attemptsAfterFirst = $autoloadAttempts;
            $second = $registry->findHandlers(BasePayload::class, $missing);
        } finally {
            spl_autoload_unregister($counter);
        }

        self::assertSame([], $first);
        self::assertSame($first, $second);
        self::assertGreaterThan(0, $attemptsAfterFirst);
        self::assertSame($attemptsAfterFirst, $autoloadAttempts, 'the second lookup must be answered from the memo');

        // The exact handler first: two empty lookups would also be "the same".
        $leaf = $registry->findHandlers(LeafPayload::class, LeafResource::class);
        self::assertSame(['App\\Handler\\H1'], array_column($leaf, 'class'));
        self::assertSame($leaf, $registry->findHandlers(LeafPayload::class, LeafResource::class));
    }

    #[Test]
    public function registering_a_handler_after_a_lookup_is_seen_by_the_next_lookup(): void
    {
        $registry = self::registryWith(BasePayload::class, BaseResource::class);
        self::assertSame(['App\\Handler\\H1'], array_column($registry->findHandlers(LeafPayload::class, LeafResource::class), 'class'));

        $registry->register(LeafPayload::class, LeafResource::class, self::meta('App\\Handler\\H2'));

        self::assertSame(
            ['App\\Handler\\H1', 'App\\Handler\\H2'],
            array_column($registry->findHandlers(LeafPayload::class, LeafResource::class), 'class'),
        );
    }

    /** @param class-string ...$classes */
    private function discoveryOf(string ...$classes): ClassDiscovery
    {
        return new class (array_values($classes)) extends ClassDiscovery {
            /** @param list<class-string> $classes */
            public function __construct(private readonly array $classes)
            {
            }

            public function initialize(): void
            {
            }

            public function findClassesWithAttribute(string $attributeClass): array
            {
                return $attributeClass === AsPayloadHandler::class ? $this->classes : [];
            }
        };
    }

    private static function registryWith(string $payload, string $resource): HandlerRegistry
    {
        $registry = new HandlerRegistry();
        $registry->register($payload, $resource, self::meta('App\\Handler\\H1'));

        return $registry;
    }

    /**
     * @return array{class: string, execution: string, transport: ?string, queue: ?string, priority: int}
     */
    private static function meta(string $class, int $priority = 0): array
    {
        return [
            'class' => $class,
            'execution' => 'sync',
            'transport' => null,
            'queue' => null,
            'priority' => $priority,
        ];
    }
}

class BasePayload
{
}

class LeafPayload extends BasePayload
{
}

class OtherPayload
{
}

class BaseResource
{
}

class LeafResource extends BaseResource
{
}

class OtherResource
{
}

#[AsPayloadHandler(payload: BasePayload::class, resource: BaseResource::class, priority: -100)]
final class LastHandler
{
}

#[AsPayloadHandler(payload: BasePayload::class, resource: BaseResource::class)]
final class PlainHandler
{
}

#[AsPayloadHandler(payload: BasePayload::class, resource: BaseResource::class, priority: 10)]
final class FirstHandler
{
}
