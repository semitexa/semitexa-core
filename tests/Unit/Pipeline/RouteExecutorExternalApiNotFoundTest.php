<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Pipeline;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Semitexa\Core\Auth\AuthBootstrapperInterface;
use Semitexa\Core\Container\RequestScopedContainer;
use Semitexa\Core\Contract\ExceptionResponseMapperInterface;
use Semitexa\Core\Contract\RouteMetadataResolverInterface;
use Semitexa\Core\Discovery\DefaultRouteMetadataResolver;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Discovery\PayloadPartRegistry;
use Semitexa\Core\Discovery\ResolvedRouteMetadata;
use Semitexa\Core\Exception\NotFoundException;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Pipeline\PreHydrationAuthGateInterface;
use Semitexa\Core\Pipeline\RouteExecutor;
use Semitexa\Core\Request;

/**
 * A NotFoundException leaves RouteExecutor so the application can serve its
 * error.404 page. On a route marked 'external_api' (#[ExternalApi]) it went the
 * same way, and an API client got the site's HTML 404 instead of the error
 * envelope every other error on that route gets (two fresh installs, core
 * 2026.12.01.0453; tk-external-api-404-skips-error-envelope).
 *
 * The exception is thrown by the pre-hydration gate, the first thing inside the
 * executor's try that a test can stand in for.
 */
final class RouteExecutorExternalApiNotFoundTest extends TestCase
{
    #[Test]
    public function an_external_api_route_answers_a_missing_record_with_the_mapped_envelope(): void
    {
        $mapper = new NotFoundRecordingMapper();

        $response = $this->execute(['external_api' => true], $mapper);

        self::assertInstanceOf(NotFoundException::class, $mapper->mapped, $mapper->mapped === null ? "nothing mapped" : $mapper->mapped::class . ": " . $mapper->mapped->getMessage());
        self::assertSame(404, $response->statusCode);
        self::assertSame('{"error":{"code":"not_found"}}', $response->content);
    }

    #[Test]
    public function any_other_route_still_lets_it_reach_the_error_404_page(): void
    {
        $mapper = new NotFoundRecordingMapper();

        try {
            $this->execute([], $mapper);
            self::fail('a NotFoundException on a page route must reach Application for error.404');
        } catch (NotFoundException $e) {
            self::assertSame('Order #42 not found.', $e->getMessage());
        }
        self::assertNull($mapper->mapped, 'the mapper is not asked: error.404 answers it');
    }

    /** @param array<string, mixed> $extensions */
    private function execute(array $extensions, NotFoundRecordingMapper $mapper): HttpResponse
    {
        $container = new NotFoundTestContainer([
            ExceptionResponseMapperInterface::class => $mapper,
            PayloadPartRegistry::class => new PayloadPartRegistry(),
            RouteMetadataResolverInterface::class => new class ($extensions) implements RouteMetadataResolverInterface {
                /** @param array<string, mixed> $extensions */
                public function __construct(private readonly array $extensions) {}

                public function resolve(DiscoveredRoute $route): ResolvedRouteMetadata
                {
                    return (new DefaultRouteMetadataResolver())->resolve($route)->withExtensions($this->extensions);
                }
            },
            PreHydrationAuthGateInterface::class => new class implements PreHydrationAuthGateInterface {
                public function gate(object $barePayload, Request $request, ?AuthBootstrapperInterface $authBootstrapper): void
                {
                    throw new NotFoundException('Order', 42);
                }
            },
        ]);
        $executor = new RouteExecutor(new RequestScopedContainer($container), $container);

        return $executor->execute(
            new DiscoveredRoute(
                path: '/api/orders/42',
                methods: ['GET'],
                name: 'orders.show',
                requestClass: \stdClass::class,
                responseClass: null,
                handlers: [],
                type: 'json',
                transport: null,
                produces: null,
                consumes: null,
                module: 'Test',
            ),
            new Request(
                method: 'GET',
                uri: '/api/orders/42',
                headers: [],
                query: [],
                post: [],
                server: ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/api/orders/42'],
                cookies: [],
            ),
        );
    }
}

final class NotFoundRecordingMapper implements ExceptionResponseMapperInterface
{
    public ?\Throwable $mapped = null;

    public function map(\Throwable $e, Request $request, ResolvedRouteMetadata $metadata): HttpResponse
    {
        $this->mapped = $e;
        $code = $e instanceof NotFoundException ? $e->getErrorCode() : 'other';

        return new HttpResponse(content: '{"error":{"code":"' . $code . '"}}', statusCode: 404);
    }
}

final class NotFoundTestContainer implements ContainerInterface
{
    /** @param array<string, mixed> $entries */
    public function __construct(private array $entries = []) {}

    public function get(string $id): mixed
    {
        if (!isset($this->entries[$id])) {
            throw new class ("no entry {$id}") extends \RuntimeException implements NotFoundExceptionInterface {};
        }

        return $this->entries[$id];
    }

    public function has(string $id): bool
    {
        return isset($this->entries[$id]);
    }
}
