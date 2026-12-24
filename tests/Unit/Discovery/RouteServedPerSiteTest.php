<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Contract\ServedPerSiteInterface;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\Http\RouteType;
use Semitexa\Core\Support\TenantModuleScopeResolver;
use Semitexa\Core\Tenant\Layer\TenantLayerInterface;
use Semitexa\Core\Tenant\Layer\TenantLayerValueInterface;
use Semitexa\Core\Tenant\TenantContextInterface;

/** A site that has no such door says nothing that a path nobody declared would not say. */
final class RouteServedPerSiteTest extends TestCase
{
    #[Test]
    public function only_the_sites_that_have_it_find_the_route_by_any_method_or_name(): void
    {
        self::assertSame(['door', 'door', ['OPTIONS', 'POST'], 'door', true], $this->asked('cloud'));
        foreach (['museum', null] as $other) {
            self::assertSame([null, null, [], null, false], $this->asked($other), $other ?? 'the root site');
        }
    }

    /** @return array{mixed, mixed, list<string>, mixed, bool} */
    private function asked(?string $tenant): array
    {
        $registry = new RouteRegistry();
        $registry->register(['path' => '/door', 'methods' => ['POST'], 'name' => 'door', 'type' => RouteType::HttpRequest->value, 'class' => OnlyOnCloud::class]);
        $site = $tenant === null ? null : new class ($tenant) implements TenantContextInterface {
            public function __construct(private readonly string $id) {}

            public function getTenantId(): string
            {
                return $this->id;
            }

            public function getLayer(TenantLayerInterface $layer): ?TenantLayerValueInterface
            {
                return null;
            }

            public function hasLayer(TenantLayerInterface $layer): bool
            {
                return false;
            }
        };
        $registry->setTenantContextProvider(static fn (): ?TenantContextInterface => $site);

        return [
            $registry->find('/door', 'POST')['name'] ?? null,
            $registry->find('/door', 'OPTIONS')['name'] ?? null,
            $registry->allowedMethods('/door'),
            $registry->findByName('door')['name'] ?? null,
            TenantModuleScopeResolver::isRouteAllowedForTenant(['class' => OnlyOnCloud::class], $site), // the sitemaps ask this
        ];
    }
}

final class OnlyOnCloud implements ServedPerSiteInterface
{
    public static function isServedOn(string $tenantId): bool
    {
        return $tenantId === 'cloud';
    }
}
