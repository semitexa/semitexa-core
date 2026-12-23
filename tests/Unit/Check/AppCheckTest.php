<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Check;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application\Service\Check\AppCheck;

/**
 * app:check says what is wrong with an app's code, with the file and the line, where the app
 * cannot start. Each project here is broken before the container, so nothing else is needed.
 */
final class AppCheckTest extends TestCase
{
    private string $root;

    /** A namespace per test: a class, once loaded, stays for the whole run. */
    private string $module;

    protected function setUp(): void
    {
        $this->module = 'Probe' . bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/app-check-' . $this->module;
        mkdir($this->root . "/src/modules/{$this->module}/src/Application", 0o777, true);
        file_put_contents($this->root . '/composer.json', '{}');
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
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

    /** PHP ends the process on this one; the command still answers, as JSON on stdout, and fails. */
    #[Test]
    public function an_error_nothing_can_catch_is_still_a_report(): void
    {
        $this->write('A', "\nfinal class A implements \\Countable {}");
        $autoload = (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName();
        self::assertIsString($autoload);
        $code = 'require ' . var_export(dirname($autoload, 2) . '/autoload.php', true) . ';'
            . '$app = new Symfony\Component\Console\Application(); $app->add(new Semitexa\Core\Application\Console\Command\AppCheckCommand());'
            . '$app->run(new Symfony\Component\Console\Input\ArrayInput(["command" => "app:check", "--json" => true]));';
        $process = proc_open([PHP_BINARY, '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->root);
        self::assertIsResource($process);
        $said = (string) stream_get_contents($pipes[1]);
        $exit = proc_close($process);

        /** @var array{ok: bool, checks: array<string, string>, problems: list<array{check: string, file: string|null, line: int|null, message: string}>} $report */
        $report = json_decode($said, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertFalse($report['ok']);
        self::assertSame([['classes', $this->file('A'), 5]], self::places($report));
        self::assertStringContainsString('Countable::count', $report['problems'][0]['message']);
        self::assertSame('skipped: a fatal error ended the check', $report['checks']['container']);
    }

    private function write(string $class, string $body): void
    {
        file_put_contents(
            $this->root . '/' . $this->file($class),
            "<?php\ndeclare(strict_types=1);\nnamespace App\\Modules\\{$this->module}\\Application;\n{$body}\n",
        );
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
