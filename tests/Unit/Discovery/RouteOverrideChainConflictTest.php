<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\RouteExposure;
use Semitexa\Core\Discovery\RouteOverrideChain;
use Semitexa\Core\Discovery\SourceOrigin;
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
    private const INSTALLED = SourceOrigin::PRIORITY_VENDOR;
    private const PACKAGE = SourceOrigin::PRIORITY_PACKAGE;
    private const APP = SourceOrigin::PRIORITY_PROJECT;
    private const MODULE = SourceOrigin::PRIORITY_MODULE;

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

    /** @return iterable<string, array{list<array{string, int, 2?: string}>, list<string>, array<string, string>}> what stands on one route, lowest level first; which of them an app took over; who is told that the route is another's */
    public static function lostRoutes(): iterable
    {
        yield 'an app where a package has a route now' => [[['Vendor\\Items', self::PACKAGE], ['App\\Items', self::APP]], ['Vendor\\Items'], ['Vendor\\Items' => 'App\\Items']];
        yield 'an installed package, and a module of the app' => [[['Vendor\\Items', self::INSTALLED], ['Module\\Items', self::MODULE]], ['Vendor\\Items'], ['Vendor\\Items' => 'Module\\Items']];
        yield 'an app that says so' => [[['Vendor\\Items', self::PACKAGE], ['App\\Items', self::APP, 'Vendor\\Items']], ['Vendor\\Items'], ['Vendor\\Items' => 'App\\Items']];
        yield 'two packages, the app and its module' => [
            [['Vendor\\Items', self::INSTALLED], ['Package\\Items', self::PACKAGE], ['App\\Items', self::APP], ['Module\\Items', self::MODULE]],
            ['Vendor\\Items', 'Package\\Items'],
            ['Vendor\\Items' => 'Module\\Items', 'Package\\Items' => 'Module\\Items', 'App\\Items' => 'Module\\Items'],
        ];
        // Of these one author can mend both, or neither is the app's to decide: as ever.
        yield 'a module over the app\'s own' => [[['App\\Items', self::APP], ['Module\\Items', self::MODULE]], [], ['App\\Items' => 'Module\\Items']];
        yield 'a module that says so' => [[['App\\Items', self::APP], ['Module\\Items', self::MODULE, 'App\\Items']], [], []];
        yield 'a workspace\'s package over an installed one' => [[['Vendor\\Items', self::INSTALLED], ['Package\\Items', self::PACKAGE]], [], ['Vendor\\Items' => 'Package\\Items']];
        yield 'a package that says so' => [[['Vendor\\Items', self::INSTALLED], ['Package\\Items', self::PACKAGE, 'Vendor\\Items']], [], []];
    }

    /**
     * An update that brought a route an app had already stopped the app: the package's handler never got a request
     * (tk-core-project-route-over-a-package-s-stops-the-app).
     *
     * @param list<array{string, int, 2?: string}> $there
     * @param list<string> $takenOver
     * @param array<string, string> $shadowedBy
     */
    #[Test]
    #[DataProvider('lostRoutes')]
    public function an_app_takes_over_the_routes_of_packages_and_no_other(array $there, array $takenOver, array $shadowedBy): void
    {
        $election = RouteOverrideChain::elect(["/items\0GET\0shared" => array_map(
            fn (array $one): array => $this->candidate($one[0], '/items', ['GET'], priority: $one[1], overrides: $one[2] ?? null),
            $there,
        )]);

        self::assertSame([$there[array_key_last($there)][0]], array_column($election['winners'], 'class'));
        self::assertSame($takenOver, $election['takenOver']);
        self::assertSame($shadowedBy, $election['shadowedBy']);
    }

    /** Only the head of the chain can be overridden, so that is the one to name. */
    #[Test]
    public function the_report_says_what_to_write(): void
    {
        $election = RouteOverrideChain::elect(["/items\0GET\0shared" => [
            $this->candidate('Vendor\\Items', '/items', ['GET'], priority: self::PACKAGE),
            $this->candidate('App\\Items', '/items', ['GET'], priority: self::APP, overrides: 'Vendor\\Items'),
            $this->candidate('Module\\Items', '/items', ['GET'], priority: self::MODULE),
        ]]);

        $over = static fn (string $lost): string => "Module\\Items (src/Items.php) replaces {$lost} (src/Items.php) on the same route without declaring overrides: {$lost} is never reached. "
            . 'If that is meant, say overrides: App\\Items::class on Module\\Items.';
        self::assertSame([$over('Vendor\\Items'), $over('App\\Items')], $election['reports']);
    }

    /** @return iterable<string, array{list<array{string, int, list<string>, 3?: list<string>}>, list<string>, list<string>}> what stands on one path, with its methods and tenants; who answers; what an app took over */
    public static function moreMethods(): iterable
    {
        yield 'POST of a package, and three methods of the app' => [
            [['Vendor\\Mcp', self::INSTALLED, ['POST']], ['Module\\Mcp', self::MODULE, ['POST', 'GET', 'DELETE']]],
            ['Module\\Mcp'],
            ['Vendor\\Mcp'],
        ];
        yield 'a page and its form of a package, and one payload of the app' => [
            [['Vendor\\Ask', self::PACKAGE, ['GET']], ['Vendor\\Answer', self::PACKAGE, ['POST']], ['App\\Ask', self::APP, ['get', 'post']]],
            ['App\\Ask'],
            ['Vendor\\Ask', 'Vendor\\Answer'],
        ];
        yield 'every tenant the package answers' => [
            [['Vendor\\Items', self::PACKAGE, ['GET'], ['a', 'b']], ['App\\Items', self::APP, ['GET', 'POST'], ['c', 'b', 'a']]],
            ['App\\Items'],
            ['Vendor\\Items'],
        ];
        yield 'other methods' => [
            [['Vendor\\Items', self::PACKAGE, ['GET']], ['App\\Items', self::APP, ['POST', 'DELETE']]],
            ['Vendor\\Items', 'App\\Items'],
            [],
        ];
        yield 'a tenant of the app beside a route for all' => [
            [['Vendor\\Items', self::PACKAGE, ['GET']], ['App\\Items', self::APP, ['GET', 'POST'], ['a']]],
            ['Vendor\\Items', 'App\\Items'],
            [],
        ];
    }

    /**
     * The same methods or more: an app with POST and GET at the address where a package brings POST answers both.
     *
     * @param list<array{string, int, list<string>, 3?: list<string>}> $there
     * @param list<string> $answer
     * @param list<string> $takenOver
     */
    #[Test]
    #[DataProvider('moreMethods')]
    public function an_app_that_answers_more_methods_takes_the_route_over_too(array $there, array $answer, array $takenOver): void
    {
        $election = RouteOverrideChain::elect($this->byRoute($there));

        self::assertSame($answer, array_column($election['winners'], 'class'));
        self::assertSame($takenOver, $election['takenOver']);
        self::assertSame(array_fill_keys($takenOver, $answer[0]), $election['shadowedBy']);
        self::assertCount(count($takenOver), $election['reports']);
    }

    #[Test]
    public function the_report_of_more_methods_says_what_to_write_too(): void
    {
        $election = RouteOverrideChain::elect($this->byRoute([['Vendor\\Mcp', self::INSTALLED, ['POST']], ['App\\Mcp', self::APP, ['POST', 'GET']]]));

        self::assertSame([
            'App\\Mcp (src/Mcp.php) answers in place of Vendor\\Mcp (src/Mcp.php) on the same path, for every method and tenant that one has: Vendor\\Mcp is never reached. '
                . 'If that is meant, say overrides: Vendor\\Mcp::class on App\\Mcp.',
        ], $election['reports']);
    }

    /** A HUG route has no path to share: its name tells it. */
    #[Test]
    public function routes_told_by_their_names_are_two_whatever_their_methods(): void
    {
        $byRoute = [];
        foreach ([['Vendor\\Ping', self::PACKAGE, ['POST']], ['App\\Pong', self::APP, ['GET', 'POST']]] as [$class, $level, $methods]) {
            $candidate = $this->candidate($class, '', $methods, priority: $level);
            $candidate['resolved'] += ['exposure' => RouteExposure::Hug, 'name' => $class];
            $byRoute[RouteOverrideChain::bucketKey($candidate['resolved']) . "\0shared"] = [$candidate];
        }

        $election = RouteOverrideChain::elect($byRoute);

        self::assertSame([['Vendor\\Ping', 'App\\Pong'], []], [array_column($election['winners'], 'class'), $election['takenOver']]);
    }

    /** One word is enough where a package has two payloads on the path: a payload has one overrides. */
    #[Test]
    public function an_app_that_says_so_hears_no_more_of_it(): void
    {
        $there = $this->byRoute([['Vendor\\Ask', self::PACKAGE, ['GET']], ['Vendor\\Answer', self::PACKAGE, ['POST']], ['App\\Ask', self::APP, ['GET', 'POST'], [], 'Vendor\\Answer']]);

        $election = RouteOverrideChain::elect($there);

        self::assertSame([['App\\Ask'], ['Vendor\\Ask', 'Vendor\\Answer'], []], [array_column($election['winners'], 'class'), $election['takenOver'], $election['reports']]);
    }

    /** A payload has one overrides, and the app's own chain needs those it has: the word goes to its first payload. */
    #[Test]
    public function the_advice_leaves_the_app_s_own_chain_as_it_is(): void
    {
        $there = [
            ['Vendor\\Mcp', self::INSTALLED, ['POST']],
            ['App\\First', self::APP, ['GET', 'POST']],
            ['App\\Second', self::APP, ['GET', 'POST'], [], 'App\\First'],
            ['App\\Third', self::APP, ['GET', 'POST'], [], 'App\\Second'],
        ];

        self::assertSame([
            'App\\Third (src/Third.php) answers in place of Vendor\\Mcp (src/Mcp.php) on the same path, for every method and tenant that one has: Vendor\\Mcp is never reached. '
                . 'If that is meant, say overrides: Vendor\\Mcp::class on App\\First.',
        ], RouteOverrideChain::elect($this->byRoute($there))['reports']);

        // Done as it says, the app starts as before, and nothing is left to say.
        $there[1] = ['App\\First', self::APP, ['GET', 'POST'], [], 'Vendor\\Mcp'];
        $election = RouteOverrideChain::elect($this->byRoute($there));

        self::assertSame([['App\\Third'], ['Vendor\\Mcp'], []], [array_column($election['winners'], 'class'), $election['takenOver'], $election['reports']]);
    }

    /** @return iterable<string, array{list<array{string, int, list<string>, 3?: list<string>}>}> */
    public static function competing(): iterable
    {
        yield 'a route the app answers in part' => [[['Vendor\\Items', self::PACKAGE, ['GET', 'POST']], ['App\\Items', self::APP, ['POST']]]];
        yield 'a route the app answers for some of its tenants' => [[['Vendor\\Items', self::PACKAGE, ['POST'], ['a', 'b']], ['App\\Items', self::APP, ['GET', 'POST'], ['b']]]];
        yield 'two payloads of the app' => [[['App\\Items', self::APP, ['POST']], ['Module\\Items', self::MODULE, ['GET', 'POST']]]];
        yield 'two packages' => [[['Vendor\\Items', self::INSTALLED, ['POST']], ['Package\\Items', self::PACKAGE, ['GET', 'POST']]]];
    }

    #[Test]
    public function two_packages_on_one_route_are_refused_under_an_app_too(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Two payloads declare the same route and neither overrides the other: Vendor\\Items (src/Items.php) and Other\\Items (src/Items.php)');

        RouteOverrideChain::elect($this->byRoute([
            ['Vendor\\Items', self::INSTALLED, ['POST']],
            ['Other\\Items', self::INSTALLED, ['POST']],
            ['App\\Items', self::APP, ['GET', 'POST']],
        ]));
    }

    /**
     * @param list<string> $methods the app's: more than either package has, or those of the second one
     */
    #[Test]
    #[TestWith([['GET', 'POST', 'DELETE']])]
    #[TestWith([['GET', 'POST']])]
    public function two_packages_that_share_a_method_are_refused_under_an_app_too(array $methods): void
    {
        $there = $this->byRoute([
            ['Vendor\\Send', self::INSTALLED, ['POST']],
            ['Other\\Items', self::PACKAGE, ['GET', 'POST']],
            ['App\\Items', self::APP, $methods],
        ]);

        try {
            RouteOverrideChain::elect($there);
            self::fail('The app starts though two packages have POST.');
        } catch (ConfigurationException $refused) {
            // Said once, and of them: the app has nothing to mend in its own.
            self::assertSame('/items answers POST in two payloads, Vendor\\Send (src/Send.php) and Other\\Items (src/Items.php): only the first registered is ever reached. Give them disjoint methods, or merge them into one payload.', $refused->getMessage());
        }
    }

    #[Test]
    public function two_packages_are_refused_once_without_an_app(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessageMatches('{^/items answers POST in two payloads, Vendor\\\\Send [^\n]+$}D');

        RouteOverrideChain::elect($this->byRoute([['Vendor\\Send', self::INSTALLED, ['POST']], ['Other\\Items', self::PACKAGE, ['GET', 'POST']]]));
    }

    /** @param list<array{string, int, list<string>, 3?: list<string>}> $there */
    #[Test]
    #[DataProvider('competing')]
    public function what_the_app_does_not_answer_whole_is_refused_as_before(array $there): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("/items answers POST in two payloads, {$there[0][0]} (src/Items.php) and {$there[1][0]} (src/Items.php)");

        RouteOverrideChain::elect($this->byRoute($there));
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
     * As the discovery sorts them: one bucket for the path, the methods and the tenants.
     *
     * @param list<array{string, int, list<string>, 3?: list<string>, 4?: string}> $there
     * @return array<string, list<array{class: string, file: string, priority: int, overrides: ?string, resolved: array<string, mixed>, module: string, tenantScopes: list<string>}>>
     */
    private function byRoute(array $there): array
    {
        $byRoute = [];
        foreach ($there as $one) {
            $candidate = $this->candidate($one[0], '/items', $one[2], priority: $one[1], overrides: $one[4] ?? null, scopes: $one[3] ?? []);
            $byRoute[RouteOverrideChain::bucketKey($candidate['resolved']) . "\0" . implode(',', ($one[3] ?? []) ?: ['shared'])][] = $candidate;
        }

        return $byRoute;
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
