<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Integration\Server;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Core\Resource\Metadata\ResourceMetadataRegistry;
use Semitexa\Core\Server\Lifecycle\InProcessWorkerStart;

/**
 * tk-calls-routes-500s-every-resource-object-route: an in-process request
 * (semitexa/testing's CallsRoutes) answered 500 on every route that renders a
 * resource object, "No ResourceObjectMetadata registered", because only a
 * worker's WorkerStartFinalize warmed the registry. The in-process start-up
 * now warms it as the worker does.
 */
final class InProcessWorkerStartWarmsResourceMetadataTest extends TestCase
{
    private const REGISTRY_STATE = ['byClass', 'byType', 'built'];

    private ?bool $startedBefore = null;

    /** @var array<string, mixed> the process-wide registry as an earlier test left it */
    private array $registryBefore = [];

    protected function setUp(): void
    {
        $this->startedBefore = self::started();
        self::setStarted(false);
        foreach (self::REGISTRY_STATE as $property) {
            $this->registryBefore[$property] = (new \ReflectionProperty(ResourceMetadataRegistry::class, $property))->getValue(self::registry());
        }
    }

    protected function tearDown(): void
    {
        self::setStarted((bool) $this->startedBefore);
        // Metadata another test registered by hand (a fixture discovery does not see) survives this one.
        foreach ($this->registryBefore as $property => $value) {
            (new \ReflectionProperty(ResourceMetadataRegistry::class, $property))->setValue(self::registry(), $value);
        }
    }

    #[Test]
    public function the_in_process_start_warms_the_resource_metadata_registry(): void
    {
        $registry = self::registry();
        $registry->reset();
        self::assertFalse($registry->isWarmed());

        InProcessWorkerStart::once();

        self::assertTrue($registry->isWarmed(), 'the first in-process request left the resource metadata registry cold');
    }

    private static function registry(): ResourceMetadataRegistry
    {
        /** @var ResourceMetadataRegistry $registry */
        $registry = ContainerFactory::get()->get(ResourceMetadataRegistry::class);

        return $registry;
    }

    private static function started(): bool
    {
        return (bool) (new \ReflectionProperty(InProcessWorkerStart::class, 'started'))->getValue();
    }

    private static function setStarted(bool $value): void
    {
        (new \ReflectionProperty(InProcessWorkerStart::class, 'started'))->setValue(null, $value);
    }
}
