<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Integration\Server;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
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
 *
 * It runs in its own process: starting a worker in-process runs every
 * WorkerStartAfterContainer hook, and the catalogs those hooks build stay in
 * the process. In the full suite they broke 21 later tests in platform-ui and
 * ssr (a test fixture named like a built-in, a component registry rebuilt
 * without a test's own components), found by release preflight 02.12.
 */
final class InProcessWorkerStartWarmsResourceMetadataTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function the_in_process_start_warms_the_resource_metadata_registry(): void
    {
        /** @var ResourceMetadataRegistry $registry */
        $registry = ContainerFactory::get()->get(ResourceMetadataRegistry::class);
        $registry->reset();
        (new \ReflectionProperty(InProcessWorkerStart::class, 'started'))->setValue(null, false);
        self::assertFalse($registry->isWarmed());

        InProcessWorkerStart::once();

        self::assertTrue($registry->isWarmed(), 'the first in-process request left the resource metadata registry cold');
    }
}
