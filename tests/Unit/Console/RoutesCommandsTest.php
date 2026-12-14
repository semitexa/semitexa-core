<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application\Console\Command\RoutesListCommand;
use Semitexa\Core\Application\Console\Command\RoutesShowCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * routes:list and routes:show over a fixed set of discovered routes
 * (tk-parity-proof-gaps): what each prints, how routes:show finds a route,
 * and that the two agree on which route an index means. Discovery itself is
 * proven elsewhere; here it is a stand-in returning what it would.
 */
final class RoutesCommandsTest extends TestCase
{
    #[Test]
    public function routes_list_json_names_every_route_with_its_access_and_module(): void
    {
        $rows = $this->json(new RoutesListCommand(), []);

        self::assertCount(3, $rows);
        self::assertSame([
            'index' => 0,
            'path' => '/orders',
            'methods' => ['GET'],
            'name' => 'orders.list',
            'class' => RoutesFixtureListOrders::class,
            'module' => 'Shop',
            'access' => 'protected',
        ], $rows[0]);
        self::assertSame(['POST'], $rows[1]['methods']);
        self::assertSame(['/', 'public', 'project'], [$rows[2]['path'], $rows[2]['access'], $rows[2]['module']], 'a class no module owns belongs to the project');
    }

    /**
     * routes:show takes "the index from routes:list" — and the JSON a script
     * or an agent reads carried no index, so the one way to reach the second
     * of two routes on one path was to read the human table.
     */
    #[Test]
    public function every_index_routes_list_prints_is_the_route_routes_show_shows(): void
    {
        $rows = $this->json(new RoutesListCommand(), []);
        self::assertCount(3, $rows, 'an empty list would compare nothing');
        foreach ($rows as $row) {
            $shown = $this->json(new RoutesShowCommand(), ['id' => (string) $row['index']]);
            self::assertSame([$row['path'], $row['methods'], $row['class']], [$shown['path'], $shown['methods'], $shown['payload']['class']]);
        }
    }

    #[Test]
    public function the_table_is_sorted_by_path_and_keeps_each_routes_index(): void
    {
        $tester = $this->runCommand(new RoutesListCommand(), []);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
        self::assertMatchesRegularExpression('/\b2\s+GET\s+\/\s.*\n.*\b0\s+GET\s+\/orders\s/s', $display, 'sorted by path, each with the index routes:show takes');
        self::assertStringContainsString('3 route(s) discovered.', $display);
    }

    #[Test]
    public function routes_show_finds_a_route_by_path_or_name_and_lists_its_handlers_by_priority(): void
    {
        $byName = $this->json(new RoutesShowCommand(), ['id' => 'orders.create']);
        $byPath = $this->json(new RoutesShowCommand(), ['id' => '/orders']);

        self::assertSame(RoutesFixtureCreateOrder::class, $byName['payload']['class']);
        self::assertSame(['Shop', 'protected'], [$byName['payload']['module'], $byName['accessType']]);
        self::assertSame([RoutesFixtureAuditHandler::class, RoutesFixtureCreateHandler::class], array_column($byName['handlers'], 'class'), 'highest priority first');
        self::assertSame(['queued', 'audit', 5], [$byName['handlers'][0]['execution'], $byName['handlers'][0]['queue'], $byName['handlers'][0]['maxRetries']]);
        self::assertSame(
            ['class' => RoutesFixtureOrderResource::class, 'handle' => 'shop.order', 'format' => 'json', 'renderer' => 'shop.order.renderer'],
            array_intersect_key((array) $byName['resource'], ['class' => 1, 'handle' => 1, 'format' => 1, 'renderer' => 1]),
            'an enum format is its value',
        );
        self::assertSame(RoutesFixtureListOrders::class, $byPath['payload']['class']);
        self::assertSame(__DIR__ . '/RoutesFixtureListOrders.php', $byPath['payload']['file']);
    }

    #[Test]
    public function routes_show_says_so_when_nothing_matches(): void
    {
        $tester = $this->runCommand(new RoutesShowCommand(), ['id' => '/nowhere']);

        self::assertSame(Command::FAILURE, $tester->getStatusCode());
        self::assertStringContainsString('Route not found: /nowhere', $tester->getDisplay());
    }

    /** The view without --json reads the same record: route, payload, resource and handlers by priority. */
    #[Test]
    public function routes_show_prints_the_route_its_resource_and_its_handlers_by_priority(): void
    {
        $tester = $this->runCommand(new RoutesShowCommand(), ['id' => 'orders.create']);
        $display = $tester->getDisplay();

        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $display);
        self::assertMatchesRegularExpression('/Methods\s+POST/', $display);
        self::assertMatchesRegularExpression('/Access\s+protected/', $display);
        self::assertMatchesRegularExpression('/Handle\s+shop\.order\s.*Format\s+json\s.*Renderer\s+shop\.order\.renderer\s/s', $display);
        self::assertStringContainsString('Handlers (2)', $display);
        self::assertMatchesRegularExpression('/RoutesFixtureAuditHandler\s+Shop\s+queued\s+10\s+queue: audit, retries: 5.*\n.*RoutesFixtureCreateHandler\s+Shop\s+sync\s+0\s+-/s', $display);
    }

    /**
     * A pattern route: routes:show looked its handlers up again with
     * findRoute(<pattern>), which matches request paths, so '/items/{slug}'
     * found nothing and printed 'No handlers registered.' for a route that
     * served 200 (tk-routes-show-parameterized-no-handlers).
     */
    #[Test]
    public function routes_show_lists_the_handlers_and_resource_of_a_pattern_route(): void
    {
        $discovery = new class extends \Semitexa\Core\Discovery\AttributeDiscovery {
            public function __construct()
            {
            }

            public function getRoutes(): array
            {
                return [['path' => '/items/{slug}', 'methods' => ['GET'], 'name' => 'items.show', 'class' => RoutesFixtureListOrders::class, 'requirements' => ['slug' => '[a-z0-9-]+']]];
            }

            public function getEnrichedRoutes(): array
            {
                return [$this->getRoutes()[0] + ['responseClass' => RoutesFixtureOrderResource::class, 'handlers' => [['class' => RoutesFixtureCreateHandler::class]]]];
            }

            /** A pattern is no request path: the real lookup finds nothing for it. */
            public function findRoute(string $path, string $method = 'GET'): ?array
            {
                return null;
            }

            public function getResolvedResponseAttributes(string $class): array
            {
                return ['handle' => 'shop.item'];
            }
        };
        $command = new RoutesShowCommand();
        (new \ReflectionProperty($command, 'attributeDiscovery'))->setValue($command, $discovery);
        (new \ReflectionProperty($command, 'moduleRegistry'))->setValue($command, new RoutesFixtureModules());
        $tester = new CommandTester($command);
        $tester->execute(['id' => 'items.show', '--json' => true], ['decorated' => false]);

        $shown = json_decode($tester->getDisplay(), true);
        self::assertIsArray($shown, $tester->getDisplay());
        $handlers = $shown['handlers'] ?? null;
        $resource = $shown['resource'] ?? null;
        self::assertIsArray($handlers);
        self::assertIsArray($resource, 'the Resource section is there');
        self::assertSame([RoutesFixtureCreateHandler::class], array_column($handlers, 'class'));
        self::assertSame(RoutesFixtureOrderResource::class, $resource['class'] ?? null);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<mixed>
     */
    private function json(Command $command, array $input): array
    {
        $tester = $this->runCommand($command, $input + ['--json' => true]);
        self::assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $decoded = json_decode($tester->getDisplay(), true);
        self::assertIsArray($decoded, 'not JSON: ' . $tester->getDisplay());

        return $decoded;
    }

    /** @param array<string, mixed> $input */
    private function runCommand(Command $command, array $input): CommandTester
    {
        (new \ReflectionProperty($command, 'attributeDiscovery'))->setValue($command, new RoutesFixtureDiscovery());
        (new \ReflectionProperty($command, 'moduleRegistry'))->setValue($command, new RoutesFixtureModules());
        $tester = new CommandTester($command);
        $tester->execute($input, ['decorated' => false]);

        return $tester;
    }
}
