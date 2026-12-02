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
    private ?bool $startedBefore = null;

    protected function setUp(): void
    {
        $this->startedBefore = self::started();
        self::setStarted(false);
    }

    protected function tearDown(): void
    {
        self::setStarted((bool) $this->startedBefore);
    }

    #[Test]
    public function the_in_process_start_warms_the_resource_metadata_registry(): void
    {
        /** @var ResourceMetadataRegistry $registry */
        $registry = ContainerFactory::get()->get(ResourceMetadataRegistry::class);
        $registry->reset();
        self::assertFalse($registry->isWarmed());

        InProcessWorkerStart::once();

        self::assertTrue($registry->isWarmed(), 'the first in-process request left the resource metadata registry cold');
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
