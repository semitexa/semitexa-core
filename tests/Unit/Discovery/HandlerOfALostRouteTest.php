<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Attribute\AbstractPayloadRoute;
use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Auth\PayloadAccessType;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\BootWarning;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Discovery\RouteRegistry;
use Semitexa\Core\Exception\ConfigurationException;
use Semitexa\Core\ModuleRegistry;
use Semitexa\Core\Support\ProjectRoot;
use Semitexa\Core\Tests\Support\StaticState;

/**
 * An app that has a route of its own at an address where a package brings one: the app's answers and it starts, and
 * the start says so (tk-core-project-route-over-a-package-s-stops-the-app). It stopped with "has a handler but never
 * gets a request" about code of the package. Whose route gives way to whose is RouteOverrideChainConflictTest's.
 */
final class HandlerOfALostRouteTest extends TestCase
{
    private string $app = '';
    private string $cwd = '';

    /** @var list<array{class: class-string, values: array<string, mixed>}> */
    private array $statics = [];

    protected function setUp(): void
    {
        $this->statics = [StaticState::snapshot(BootDiagnostics::class), StaticState::snapshot(ProjectRoot::class)];
        $this->cwd = (string) getcwd();
        // What stands under its src/ is the app's own code, whatever else is loaded.
        $this->app = sys_get_temp_dir() . '/app-over-a-package-' . bin2hex(random_bytes(4));
        mkdir($this->app . '/src/modules', 0777, true);
        file_put_contents($this->app . '/composer.json', '{}');
        chdir($this->app);
        ProjectRoot::reset();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        array_map(StaticState::restore(...), $this->statics);
        exec('rm -rf ' . escapeshellarg($this->app));
    }

    #[Test]
    public function the_app_s_own_routes_answer_and_the_handlers_of_the_package_rest(): void
    {
        $items = $this->ownPayload("path: '/items'");
        $item = $this->ownPayload("path: '/items/{id}', methods: ['GET', 'DELETE']");
        $handler = $this->ownHandler($items);

        $said = $this->discover([PackageItems::class, PackageItem::class, $items, $item], [HandlerOfPackageItems::class, HandlerOfPackageItem::class, $handler]);

        self::assertSame([
            "{$items} replaces " . PackageItems::class . ' on the same route without declaring overrides',
            "{$item} answers in place of " . PackageItem::class . ' on the same path, for every method and tenant that one has',
        ], array_map(static fn (string $line): string => (string) preg_replace('/ \([^)]+\)|: .*/', '', $line), $said['warnings']));
        self::assertSame(['/items' => $items, '/items/{id}' => $item], $said['routes']);
        self::assertSame([$handler], $said['handlers']);
    }

    #[Test]
    public function one_that_says_so_starts_without_a_word(): void
    {
        $items = $this->ownPayload("path: '/items', overrides: \\" . PackageItems::class . '::class');

        self::assertSame(
            ['routes' => ['/items' => $items], 'handlers' => [], 'warnings' => []],
            $this->discover([PackageItems::class, $items], [HandlerOfPackageItems::class]),
        );
    }

    /** Two payloads of the app itself: one of them is a mistake, and its handler would be dead without a word. */
    #[Test]
    public function a_module_that_takes_the_route_of_the_app_s_own_code_is_refused_by_name(): void
    {
        $items = $this->ownPayload("path: '/items'");
        $handler = $this->ownHandler($items);
        $module = $this->ownPayload("path: '/items'", 'src/modules/Items/src/');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("{$items} has a handler ({$handler}) but never gets a request: {$module} declares the same route");

        $this->discover([$items, $module], [$handler]);
    }

    /** It says overrides, which makes the route its own and not the handler: that one is the app's to bind. */
    #[Test]
    public function so_is_one_that_says_so_and_does_not_extend_it(): void
    {
        $items = $this->ownPayload("path: '/items'");
        $handler = $this->ownHandler($items);
        $module = $this->ownPayload("path: '/items', overrides: \\{$items}::class", 'src/modules/Items/src/');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("no discovered route. Missing: {$items}");

        $this->discover([$items, $module], [$handler]);
    }

    /** @return iterable<string, array{string}> what the app's payload says beside its path */
    public static function wordsOfTheApp(): iterable
    {
        yield 'nothing' => [''];
        yield 'that it was meant' => [', overrides: \\' . PackageItems::class . '::class'];
    }

    /** The package's own handler rests; the app's is code its author can mend, and would be dead without a word. */
    #[Test]
    #[DataProvider('wordsOfTheApp')]
    public function a_handler_of_the_app_for_the_package_s_payload_does_not_rest(string $says): void
    {
        $items = $this->ownPayload("path: '/items'{$says}");
        $handler = $this->ownHandler(PackageItems::class);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(PackageItems::class . " has a handler ({$handler}) but never gets a request: {$items} declares the same route");

        $this->discover([PackageItems::class, $items], [HandlerOfPackageItems::class, $handler]);
    }

    #[Test]
    public function a_payload_that_extends_the_package_s_has_its_handlers_as_before(): void
    {
        $items = $this->ownPayload("path: '/open-items'", extends: PackageOpenItems::class);

        self::assertSame(
            ['routes' => ['/open-items' => $items], 'handlers' => [HandlerOfPackageOpenItems::class]],
            array_diff_key($this->discover([PackageOpenItems::class, $items], [HandlerOfPackageOpenItems::class]), ['warnings' => true]),
        );
    }

    #[Test]
    public function a_handler_whose_payload_is_no_route_at_all_is_refused(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('no discovered route. Missing: ' . PackageItem::class);

        $this->discover([PackageItems::class], [HandlerOfPackageItems::class, HandlerOfPackageItem::class]);
    }

    /**
     * @param list<string> $payloads
     * @param list<string> $handlers
     * @return array{routes: array<string, string>, handlers: list<string>, warnings: list<string>} path => payload, who answers there, what the start said
     */
    private function discover(array $payloads, array $handlers): array
    {
        $classes = $this->createStub(ClassDiscovery::class);
        $classes->method('findClassesWithAttributeInstanceof')->willReturn($payloads);
        $classes->method('findClassesWithAttribute')->willReturnCallback(static fn (string $attribute): array => $attribute === AsPayloadHandler::class ? $handlers : []);
        $modules = $this->createStub(ModuleRegistry::class);
        $modules->method('isClassActive')->willReturn(true);
        $diagnostics = BootDiagnostics::begin();
        $discovery = new AttributeDiscovery($classes, $modules, new RouteRegistry());
        $discovery->initialize();

        return [
            'routes' => array_column($discovery->getRoutes(), 'class', 'path'),
            'handlers' => array_column(array_merge(...array_map(
                static fn (array $route): array => $discovery->getHandlerRegistry()->findHandlers($route['class'], \stdClass::class),
                $discovery->getRoutes(),
            )), 'class'),
            'warnings' => array_map(static fn (BootWarning $said): string => $said->message, $diagnostics->getWarnings()),
        ];
    }

    private function ownPayload(string $route, string $in = 'src/', string $extends = ''): string
    {
        return $this->own('Payload', '#[\\' . RouteOfThisTest::class . "({$route})]", $in, $extends);
    }

    private function ownHandler(string $payload): string
    {
        return $this->own('Handler', '#[\\' . AsPayloadHandler::class . "(payload: \\{$payload}::class, resource: \\stdClass::class)]", 'src/');
    }

    private function own(string $what, string $attribute, string $in, string $extends = ''): string
    {
        $extends = $extends === '' ? '' : " extends \\{$extends}";
        $name = $what . bin2hex(random_bytes(6));
        is_dir("{$this->app}/{$in}") || mkdir("{$this->app}/{$in}", 0777, true);
        file_put_contents("{$this->app}/{$in}{$name}.php", "<?php\nnamespace AppOfThisTest;\n{$attribute}\nfinal class {$name}{$extends}\n{\n}\n");
        require "{$this->app}/{$in}{$name}.php";

        return "AppOfThisTest\\{$name}";
    }
}

/** The attributes an app writes are the authorization package's: this is one of their kind. */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class RouteOfThisTest extends AbstractPayloadRoute
{
    /** @param list<string> $methods */
    public function __construct(string $path, ?string $overrides = null, array $methods = ['GET'])
    {
        parent::__construct(path: $path, methods: $methods, overrides: $overrides, responseWith: \stdClass::class);
    }

    public function getAccessType(): PayloadAccessType
    {
        return PayloadAccessType::Protected;
    }
}

#[RouteOfThisTest(path: '/items')]
final class PackageItems
{
}

#[RouteOfThisTest(path: '/items/{id}')]
final class PackageItem
{
}

#[RouteOfThisTest(path: '/open-items')]
class PackageOpenItems
{
}

#[AsPayloadHandler(payload: PackageItems::class, resource: \stdClass::class)]
final class HandlerOfPackageItems
{
}

#[AsPayloadHandler(payload: PackageItem::class, resource: \stdClass::class)]
final class HandlerOfPackageItem
{
}

#[AsPayloadHandler(payload: PackageOpenItems::class, resource: \stdClass::class)]
final class HandlerOfPackageOpenItems
{
}
