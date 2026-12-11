<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\RouteOverrideChain;
use Semitexa\Core\Exception\ConfigurationException;

/**
 * Two payloads competing for one request are refused at boot instead of one
 * of them going silently unreached (tk-route-same-path-overlapping-methods-
 * shadowed-silently). Measured 2026-12-11: no same-scope pair exists today in
 * the packages, src/modules, the portal or apartments, so the refusals break
 * nothing that boots now.
 */
final class RouteOverrideChainConflictTest extends TestCase
{
    #[Test]
    public function two_payloads_of_one_source_level_on_one_route_are_refused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('App\\Items (src/Items.php) and App\\OtherItems (src/OtherItems.php)');

        RouteOverrideChain::select([
            $this->candidate('App\\Items', '/items', ['GET'], priority: 10),
            $this->candidate('App\\OtherItems', '/items', ['GET'], priority: 10),
        ]);
    }

    #[Test]
    public function a_higher_source_level_still_wins_and_the_loser_is_reported(): void
    {
        $shadowed = [];
        $winner = RouteOverrideChain::select([
            $this->candidate('Vendor\\Items', '/items', ['GET'], priority: 1),
            $this->candidate('App\\Items', '/items', ['GET'], priority: 10),
        ], $shadowed);

        self::assertSame('App\\Items', $winner['class'] ?? null);
        self::assertSame([['App\\Items', 'Vendor\\Items']], array_map(
            static fn (array $pair): array => [$pair['winner']['class'], $pair['shadowed']['class']],
            $shadowed,
        ));
    }

    #[Test]
    public function a_declared_override_is_not_reported(): void
    {
        $shadowed = [];
        $winner = RouteOverrideChain::select([
            $this->candidate('Vendor\\Items', '/items', ['GET'], priority: 1),
            $this->candidate('App\\Items', '/items', ['GET'], priority: 10, overrides: 'Vendor\\Items'),
        ], $shadowed);

        self::assertSame('App\\Items', $winner['class'] ?? null);
        self::assertSame([], $shadowed, 'an override the author declared is not a surprise');
    }

    #[Test]
    public function the_same_path_with_intersecting_methods_is_refused(): void
    {
        $conflicts = RouteOverrideChain::crossBucketConflicts([
            "/items\0GET\0" => $this->candidate('App\\ListItems', '/items', ['GET']),
            "/items\0GET,POST\0" => $this->candidate('App\\SaveItems', '/items', ['GET', 'POST']),
        ]);

        self::assertCount(1, $conflicts['refuse']);
        self::assertStringContainsString('/items answers GET in two payloads, App\\ListItems', $conflicts['refuse'][0]);
        self::assertSame([], $conflicts['report']);
    }

    #[Test]
    public function disjoint_methods_on_one_path_are_two_routes(): void
    {
        $conflicts = RouteOverrideChain::crossBucketConflicts([
            "/items\0GET\0" => $this->candidate('App\\ListItems', '/items', ['GET']),
            "/items\0POST\0" => $this->candidate('App\\SaveItems', '/items', ['POST']),
        ]);

        self::assertSame(['refuse' => [], 'report' => []], $conflicts);
    }

    #[Test]
    public function different_tenant_scopes_may_share_a_route(): void
    {
        $conflicts = RouteOverrideChain::crossBucketConflicts([
            "/\0GET\0museum" => $this->candidate('Museum\\Home', '/', ['GET'], scopes: ['museum']),
            "/\0GET,POST\0shop" => $this->candidate('Shop\\Home', '/', ['GET', 'POST'], scopes: ['shop']),
        ]);

        self::assertSame(['refuse' => [], 'report' => []], $conflicts);
    }

    #[Test]
    public function overlapping_tenant_sets_compete_for_the_shared_tenant(): void
    {
        $conflicts = RouteOverrideChain::crossBucketConflicts([
            "/items\0GET\0a,b" => $this->candidate('Alpha\\Items', '/items', ['GET'], scopes: ['a', 'b']),
            "/items\0GET,POST\0b,c" => $this->candidate('Beta\\Items', '/items', ['GET', 'POST'], scopes: ['b', 'c']),
        ]);

        self::assertCount(1, $conflicts['refuse']);
        self::assertStringContainsString('Alpha\\Items', $conflicts['refuse'][0]);
    }

    #[Test]
    public function a_scoped_route_beside_a_shared_one_is_the_tenant_fallback(): void
    {
        $conflicts = RouteOverrideChain::crossBucketConflicts([
            "/\0GET\0shared" => $this->candidate('App\\Home', '/', ['GET']),
            "/\0GET,POST\0museum" => $this->candidate('Museum\\Home', '/', ['GET', 'POST'], scopes: ['museum']),
        ]);

        self::assertSame(['refuse' => [], 'report' => []], $conflicts);
    }

    #[Test]
    public function a_shadowed_payload_names_the_routes_final_owner(): void
    {
        $election = RouteOverrideChain::elect(["/items\0GET\0shared" => [
            $this->candidate('Vendor\\Items', '/items', ['GET'], priority: 1),
            $this->candidate('Project\\Items', '/items', ['GET'], priority: 10),
            $this->candidate('Module\\Items', '/items', ['GET'], priority: 20),
        ]]);

        self::assertSame(['Module\\Items'], array_column($election['winners'], 'class'));
        self::assertSame(['Vendor\\Items' => 'Module\\Items', 'Project\\Items' => 'Module\\Items'], $election['shadowedBy']);
    }

    #[Test]
    public function an_implicit_replacement_takes_the_route_from_the_whole_override_chain(): void
    {
        $election = RouteOverrideChain::elect(["/items\0GET\0shared" => [
            $this->candidate('Vendor\\Items', '/items', ['GET'], priority: 1),
            $this->candidate('Project\\Items', '/items', ['GET'], priority: 10, overrides: 'Vendor\\Items'),
            $this->candidate('Module\\Items', '/items', ['GET'], priority: 20),
        ]]);

        self::assertSame(['Module\\Items'], array_column($election['winners'], 'class'));
        self::assertSame(['Vendor\\Items' => 'Module\\Items', 'Project\\Items' => 'Module\\Items'], $election['shadowedBy']);
    }

    #[Test]
    public function paths_of_one_shape_are_reported_not_refused(): void
    {
        $conflicts = RouteOverrideChain::crossBucketConflicts([
            "/x/{id}\0GET\0" => $this->candidate('App\\ById', '/x/{id}', ['GET']),
            "/x/{slug}\0GET\0" => $this->candidate('App\\BySlug', '/x/{slug}', ['GET']),
        ]);

        self::assertSame([], $conflicts['refuse']);
        self::assertCount(1, $conflicts['report']);
        self::assertStringContainsString('/x/{id} and /x/{slug} have the same shape', $conflicts['report'][0]);
    }

    /**
     * @param list<string> $methods
     * @param list<string> $scopes
     * @return array{class: string, file: string, priority: int, overrides: ?string, resolved: array<string, mixed>, module: string, tenantScopes: list<string>}
     */
    private function candidate(string $class, string $path, array $methods, int $priority = 10, ?string $overrides = null, array $scopes = []): array
    {
        return [
            'class' => $class,
            'file' => 'src/' . substr($class, (int) strrpos($class, '\\') + 1) . '.php',
            'priority' => $priority,
            'overrides' => $overrides,
            'resolved' => ['path' => $path, 'methods' => $methods],
            'module' => 'project',
            'tenantScopes' => $scopes,
        ];
    }
}
