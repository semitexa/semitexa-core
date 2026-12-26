<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Check;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application\Service\Check\AppCheck;
use Semitexa\Core\Application\Service\Check\AppProblem;
use Semitexa\Core\Container\Exception\InjectionException;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\RouteOverrideChain;
use Semitexa\Core\Discovery\SourceOrigin;
use Semitexa\Core\Log\AsyncJsonLogger;
use Semitexa\Core\Tool\AppCatalog;

/**
 * app:check says what is wrong with an app's code, with the file and the line, where the app
 * cannot start. Each project here is broken before the container, so nothing else is needed.
 */
final class AppCheckTest extends TestCase
{
    private string $root;

    /** A namespace per test: a class, once loaded, stays for the whole run. */
    private string $module;

    /** @var list<array{\Composer\Autoload\ClassLoader, array<string, mixed>}> a check adds the project's modules to Composer's loader */
    private array $loaders = [];

    protected function setUp(): void
    {
        $this->module = 'Probe' . bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/app-check-' . $this->module;
        mkdir($this->root . "/src/modules/{$this->module}/src/Application", 0o777, true);
        file_put_contents($this->root . '/composer.json', '{}');
        foreach (\Composer\Autoload\ClassLoader::getRegisteredLoaders() as $loader) {
            $state = [];
            foreach (['prefixLengthsPsr4', 'prefixDirsPsr4', 'missingClasses'] as $property) {
                $state[$property] = (new \ReflectionProperty($loader, $property))->getValue($loader);
            }
            $this->loaders[] = [$loader, $state];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->loaders as [$loader, $state]) {
            foreach ($state as $property => $value) {
                (new \ReflectionProperty($loader, $property))->setValue($loader, $value);
            }
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    #[Test]
    public function every_file_that_does_not_parse_is_named_with_its_line(): void
    {
        $this->write('A', "final class A {\n  public function x( { }\n}");
        $this->write('B', "final class B {\n\n  public int = 3;\n}");

        $report = $this->check();

        self::assertFalse($report['ok']);
        self::assertSame([['syntax', $this->file('A'), 5], ['syntax', $this->file('B'), 6]], self::places($report));
        self::assertSame('failed', $report['checks']['syntax']);
        self::assertSame('skipped: fix the problems above first', $report['checks']['container']);
        self::assertSame('skipped: fix the problems above first', $report['checks']['apps']);
        self::assertSame('skipped: fix the problems above first', $report['checks']['lint:handlers']);
    }

    #[Test]
    public function a_class_that_does_not_load_is_named_and_the_others_are_still_checked(): void
    {
        $this->write('A', 'final class A extends \App\Nowhere {}');
        $this->write('Right', "\nfinal class Wrong {}");
        $this->write('Fine', 'final class Fine {}');

        $report = $this->check();

        self::assertSame([['classes', $this->file('A'), 4], ['classes', $this->file('Right'), 5]], self::places($report));
        self::assertSame('Class "App\Nowhere" not found', $report['problems'][0]['message']);
        self::assertStringContainsString("App\\Modules\\{$this->module}\\Application\\Wrong is not found by its name", $report['problems'][1]['message']);
        self::assertSame(['ok', 'failed'], [$report['checks']['syntax'], $report['checks']['classes']]);
    }

    /** ClassDiscovery takes the first type of a file: a service behind a small interface was never built, silently. */
    #[Test]
    public function an_attribute_the_framework_never_reads_is_a_problem_and_a_plain_helper_type_is_not(): void
    {
        $this->write('Service', "interface Port {}\n#[\\Semitexa\\Core\\Attribute\\AsService]\nfinal class Service {}");
        $this->write('Pair', "final class Pair {}\nfinal class Half {}");

        $report = $this->check();

        self::assertSame([['classes', $this->file('Service'), 6]], self::places($report));
        self::assertStringContainsString('reads the first type of a file only', $report['problems'][0]['message']);
    }

    /** A module's tests are parsed, and not loaded: their mappings are the test runner's. */
    #[Test]
    public function a_modules_tests_are_only_parsed(): void
    {
        mkdir($this->root . "/src/modules/{$this->module}/tests");
        file_put_contents($this->root . "/src/modules/{$this->module}/tests/ATest.php", "<?php\nfinal class ATest extends \\NoSuchRunner {}");
        $this->write('Bad', 'final class Bad extends \App\Nowhere {}');

        $report = $this->check();

        self::assertSame([['classes', $this->file('Bad'), 4]], self::places($report));
        self::assertSame([2, 1], [$report['files'], $report['classes']]);
    }

    /** Refused by the compiler and not the parser, and in a module that is a link. */
    #[Test]
    public function a_linked_module_is_read_and_a_link_back_up_ends(): void
    {
        $linked = $this->root . '/elsewhere';
        mkdir($linked . '/src', 0o777, true);
        file_put_contents($linked . '/src/A.php', "<?php\n\n\"\\u{110000}\";");
        symlink($linked, $this->root . '/src/modules/Linked');
        symlink($this->root . '/src', $linked . '/back');

        $report = $this->check();

        self::assertSame([['syntax', 'src/modules/Linked/src/A.php', 3]], self::places($report));
        self::assertSame(1, $report['files']);
    }

    /** What a loaded file prints, and a buffer it leaves open, stay out of the report. */
    #[Test]
    public function the_report_is_all_there_is_on_stdout(): void
    {
        $this->write('Loud', "echo 'A'; ob_start(); echo 'B'; ob_start(); final class Loud {}\nfinal class Wrong2 extends \App\Nowhere {}");

        [$said, $exit] = $this->command();

        self::assertSame(1, $exit);
        /** @var array{artifact: string, ok: bool, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} $report */
        $report = json_decode($said, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['semitexa-core.app-check/v1', false], [$report['artifact'], $report['ok']]);
        self::assertSame([['classes', $this->file('Loud'), 5]], self::places($report));
    }

    /** PHP names the file where it really is; the report names it where the app has it, with the line. */
    #[Test]
    public function a_mistake_in_a_module_linked_from_elsewhere_keeps_its_line(): void
    {
        $elsewhere = $this->root . '-elsewhere';
        mkdir($elsewhere . '/src', 0o777, true);
        $linked = $this->module . 'Linked';
        file_put_contents($elsewhere . '/src/Far.php', "<?php\n\nnamespace App\\Modules\\{$linked};\n\nfinal class Far extends \\App\\Nowhere {}\n");
        symlink($elsewhere, $this->root . '/src/modules/' . $linked);
        try {
            self::assertSame([['classes', "src/modules/{$linked}/src/Far.php", 5]], self::places($this->check()));
        } finally {
            unlink($elsewhere . '/src/Far.php');
            rmdir($elsewhere . '/src');
            rmdir($elsewhere);
        }
    }

    /** ob_start() without flags cannot be undone: the report still goes out, and the check ends. */
    #[Test]
    public function a_buffer_that_cannot_be_removed_does_not_hold_the_check(): void
    {
        $this->write('Stuck', "echo 'A'; ob_start(null, 0, 0); echo 'B'; final class Stuck {}\nfinal class Wrong3 extends \\App\\Nowhere {}");

        [$said, $exit] = $this->command();

        self::assertSame(1, $exit);
        /** @var array{artifact: string, ok: bool, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} $report */
        $report = json_decode($said, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['semitexa-core.app-check/v1', false], [$report['artifact'], $report['ok']]);
        self::assertSame([['classes', $this->file('Stuck'), 5]], self::places($report));
    }

    /** The container throws it from the framework's own file, about a class of the app. */
    #[Test]
    public function a_command_skipped_for_an_unbound_injection_is_the_apps_problem_and_a_packages_skip_is_not(): void
    {
        $this->write('Cmd', "\nfinal class Cmd {}");
        $this->write('Bad', 'final class Bad extends \App\Nowhere {}');
        $check = new AppCheck($this->root);
        $check->run(); // makes the module's classes loadable
        $class = "App\\Modules\\{$this->module}\\Application\\Cmd";
        $failure = new InjectionException($class, 'port', 'Port', 'readonly', "Cannot inject {$class}::\$port");
        $current = new \ReflectionProperty(BootDiagnostics::class, 'current');
        $held = $current->getValue();
        try {
            BootDiagnostics::begin();
            BootDiagnostics::current()->skip('Console', "Skip {$class}: " . $failure->getMessage(), $failure);
            BootDiagnostics::current()->skip('Console', "Skip App\\Modules\\{$this->module}\\Application\\Bad: a part it needs is absent", new \RuntimeException('absent'));
            BootDiagnostics::current()->skip('Console', 'Skip ' . AppCheck::class . ': an optional part is absent', new \RuntimeException('absent'));
            /** @var list<AppProblem> $problems */
            $problems = (new \ReflectionMethod($check, 'bootProblems'))->invoke($check);
        } finally {
            $current->setValue(null, $held);
        }

        self::assertCount(1, $problems);
        self::assertSame([$this->file('Cmd'), 5], [$problems[0]->file, $problems[0]->line]);
        self::assertStringContainsString('::$port', $problems[0]->message);
    }

    /** The app starts, and its own route answers: the check asks for the word that says it was meant. */
    #[Test]
    public function a_route_the_app_took_from_a_package_is_said_at_the_app_s_payload(): void
    {
        $this->write('Items', 'final class Items {}');
        $check = new AppCheck($this->root);
        $check->run(); // makes the module's classes loadable
        $items = "App\\Modules\\{$this->module}\\Application\\Items";
        $route = static fn (string $class, int $priority): array => [
            'class' => $class, 'file' => 'Items.php', 'priority' => $priority, 'overrides' => null,
            'resolved' => ['path' => '/items', 'methods' => ['GET']], 'module' => 'project', 'tenantScopes' => [],
        ];
        $current = new \ReflectionProperty(BootDiagnostics::class, 'current');
        $held = $current->getValue();
        try {
            BootDiagnostics::begin();
            foreach (RouteOverrideChain::elect(["/items\0GET\0shared" => [$route(AppCheck::class, SourceOrigin::PRIORITY_VENDOR), $route($items, SourceOrigin::PRIORITY_MODULE)]])['reports'] as $report) {
                BootDiagnostics::current()->skip('AttributeDiscovery', $report);
            }
            /** @var list<AppProblem> $problems */
            $problems = (new \ReflectionMethod($check, 'bootProblems'))->invoke($check);
        } finally {
            $current->setValue(null, $held);
        }

        self::assertCount(1, $problems);
        self::assertSame([$this->file('Items'), 4], [$problems[0]->file, $problems[0]->line]);
        self::assertStringEndsWith('If that is meant, say overrides: ' . AppCheck::class . "::class on {$items}.", $problems[0]->message);
    }

    /** The class is the app's though PHP names its file outside the app's directory. */
    #[Test]
    public function a_boot_warning_about_a_linked_module_is_the_apps_problem(): void
    {
        $elsewhere = $this->root . '-elsewhere';
        mkdir($elsewhere . '/src', 0o777, true);
        $linked = $this->module . 'Linked';
        file_put_contents($elsewhere . '/src/Near.php', "<?php\n\nnamespace App\\Modules\\{$linked};\n\nfinal class Near {}\n");
        symlink($elsewhere, $this->root . '/src/modules/' . $linked);
        $current = new \ReflectionProperty(BootDiagnostics::class, 'current');
        $held = $current->getValue();
        try {
            $check = new AppCheck($this->root);
            $check->run();
            require_once $elsewhere . '/src/Near.php';
            BootDiagnostics::begin();
            BootDiagnostics::current()->skip('Console', "Skip App\\Modules\\{$linked}\\Near: it could not be built", new \RuntimeException('no'));
            /** @var list<AppProblem> $problems */
            $problems = (new \ReflectionMethod($check, 'bootProblems'))->invoke($check);
        } finally {
            $current->setValue(null, $held);
            unlink($elsewhere . '/src/Near.php');
            rmdir($elsewhere . '/src');
            rmdir($elsewhere);
        }

        self::assertCount(1, $problems);
        self::assertSame(["src/modules/{$linked}/src/Near.php", 5], [$problems[0]->file, $problems[0]->line]);
    }

    /** The class loads and the container builds: only what reads the attributes can say this. */
    #[Test]
    public function what_the_code_says_of_an_app_wrongly_is_the_apps_problem_and_a_packages_is_not(): void
    {
        $this->write('Orders', "use Semitexa\\Core\\Tool\\{AppWindow, AsApp};\n\n#[AsApp(name: 'orders', title: 'Orders', entry: '/orders')]\n#[AppWindow('record', buttons: ['delete'])]\nfinal class Orders {}");
        $this->write('OrdersArchive', "#[\\Semitexa\\Core\\Tool\\AsApp(name: 'orders-archive', title: 'Archive', entry: '/orders?archive=1')]\nfinal class OrdersArchive {}");
        $this->write('Bad', 'final class Bad extends \App\Nowhere {}');
        $check = new AppCheck($this->root);
        $check->run(); // makes the module's classes loadable
        /** @var array{class-string, class-string} $classes */
        $classes = ["App\\Modules\\{$this->module}\\Application\\Orders", "App\\Modules\\{$this->module}\\Application\\OrdersArchive"];

        /** @var list<AppProblem> $problems */
        $problems = (new \ReflectionMethod($check, 'appProblems'))->invoke($check, new AppCatalog(classes: [CheckedPackageClass::class, ...$classes]));

        // The two share an entry path too, which is no mistake by itself: each route there may say whose it is.
        self::assertCount(1, $problems);
        self::assertSame(['apps', $this->file('Orders'), 8], [$problems[0]->check, $problems[0]->file, $problems[0]->line]);
        self::assertSame("{$classes[0]} has an #[AppWindow] that cannot be read: a window has no button \"delete\", only save, reset, cancel.", $problems[0]->message);
    }

    /** Every check is in the report: one that needs a container says that there is none. */
    #[Test]
    public function what_needs_the_container_did_not_run_when_it_does_not_build(): void
    {
        $this->write('Stuck', "#[\\Semitexa\\Core\\Attribute\\AsService]\nfinal class Stuck {\n  #[\\Semitexa\\Core\\Attribute\\InjectAsReadonly] protected \\Countable \$port;\n}");
        $this->discovers(['Stuck']);
        [$said, $exit] = $this->command();

        /** @var array{checks: array<string, string>, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} $report */
        $report = json_decode($said, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertSame([['container', $this->file('Stuck'), 5]], self::places($report));
        self::assertStringContainsString('::$port', $report['problems'][0]['message']);
        $none = 'skipped: the container did not build';
        self::assertSame(['syntax' => 'ok', 'classes' => 'ok', 'container' => 'failed', 'apps' => $none] + array_fill_keys(AppCheck::LINTS, $none), $report['checks']);
    }

    /** With LOG_REMOTE every line of the log goes out over the network too, and the check uses none. */
    #[Test]
    public function what_is_logged_during_the_check_stays_on_the_machine(): void
    {
        $this->write('Orders', "#[\\Semitexa\\Core\\Tool\\AsApp(name: 'orders', title: 'Orders', entry: '/orders')]\n#[\\Semitexa\\Core\\Tool\\AppWindow('record', buttons: ['delete'])]\nfinal class Orders {}");
        $this->discovers(['Orders'], [AsyncJsonLogger::class]);
        $collector = stream_socket_server('udp://127.0.0.1:0', flags: STREAM_SERVER_BIND);
        self::assertIsResource($collector);
        stream_set_blocking($collector, false);
        file_put_contents($this->root . '/.env', 'LOG_REMOTE=udp://' . stream_socket_get_name($collector, false) . "\n");

        // The same mistake, found by a server: it is logged, and the collector gets it.
        $this->php('(new Semitexa\Core\Tool\AppCatalog())->problems();');
        self::assertStringContainsString('a window has no button', (string) stream_socket_recvfrom($collector, 65_535));

        [$said] = $this->command();
        self::assertStringContainsString('a window has no button', $said);
        self::assertFalse(stream_socket_recvfrom($collector, 65_535), 'nothing was sent');
    }

    /** PHP ends the process on this one; the command still answers, as JSON on stdout, and fails. */
    #[Test]
    public function an_error_nothing_can_catch_is_still_a_report(): void
    {
        $this->write('A', "\nfinal class A implements \\Countable {}");
        [$said, $exit] = $this->command();

        /** @var array{ok: bool, checks: array<string, string>, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} $report */
        $report = json_decode($said, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertFalse($report['ok']);
        self::assertSame([['classes', $this->file('A'), 5]], self::places($report));
        self::assertStringContainsString('Countable::count', $report['problems'][0]['message']);
        self::assertSame('skipped: a fatal error ended the check', $report['checks']['container']);
    }

    /** It leaves no error behind, and its exit code is that of a success. */
    #[Test]
    public function an_exit_in_the_apps_code_is_a_failed_check_and_not_a_quiet_success(): void
    {
        $this->write('Quit', 'exit; final class Quit {}');
        [$said, $exit] = $this->command();

        /** @var array{ok: bool, checks: array<string, string>, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} $report */
        $report = json_decode($said, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertFalse($report['ok']);
        self::assertSame([['classes', $this->file('Quit'), null]], self::places($report));
        self::assertStringContainsString('exit or die', $report['problems'][0]['message']);
        self::assertSame('skipped: an exit ended the check', $report['checks']['container']);
    }

    /** @return array{string, int} what app:check --json prints in a process of its own, and its exit code */
    private function command(): array
    {
        return $this->php('$app = new Symfony\Component\Console\Application(); $app->add(new Semitexa\Core\Application\Console\Command\AppCheckCommand());'
            . '$app->run(new Symfony\Component\Console\Input\ArrayInput(["command" => "app:check", "--json" => true]));');
    }

    /** @return array{string, int} what $code prints in a process of its own, started in the project, and its exit code */
    private function php(string $code): array
    {
        $autoload = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($autoload);
        $code = 'require ' . var_export(dirname($autoload, 2) . '/autoload.php', true) . ';' . $code;
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->root);
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        $exit = proc_close($process);

        return [$said, $exit];
    }

    private function write(string $class, string $body): void
    {
        file_put_contents(
            $this->root . '/' . $this->file($class),
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Modules\\{$this->module}\\Application;\n{$body}\n",
        );
    }

    /**
     * What Composer's class map says of the project, which is what the container finds its classes by.
     *
     * @param list<string> $written classes of the project's module
     * @param list<class-string> $packages
     */
    private function discovers(array $written, array $packages = []): void
    {
        $map = [];
        foreach ($written as $class) {
            $map["App\\Modules\\{$this->module}\\Application\\{$class}"] = $this->root . '/' . $this->file($class);
        }
        foreach ($packages as $class) {
            $map[$class] = (new \ReflectionClass($class))->getFileName();
        }
        mkdir($this->root . '/vendor/composer', 0o777, true);
        file_put_contents($this->root . '/vendor/composer/autoload_classmap.php', '<?php return ' . var_export($map, true) . ';');
        file_put_contents($this->root . '/vendor/composer/autoload_psr4.php', '<?php return [];');
    }

    private function file(string $class): string
    {
        return "src/modules/{$this->module}/src/Application/{$class}.php";
    }

    /** @return array{ok: bool, files: int, classes: int, checks: array<string, string>, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} */
    private function check(): array
    {
        $check = new AppCheck($this->root);
        $check->run();

        return $check->report();
    }

    /**
     * @param array{problems: list<array{check: string, file: string|null, line: int|null, message: string}>} $report
     *
     * @return list<array{string, string|null, int|null}>
     */
    private static function places(array $report): array
    {
        return array_map(static fn (array $problem): array => [$problem['check'], $problem['file'], $problem['line']], $report['problems']);
    }
}

/** Outside of the project the check is about, as a package's class is. */
#[\Semitexa\Core\Tool\AppWindow('record')]
final class CheckedPackageClass
{
}
