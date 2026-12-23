<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\ContainerBuildProbe;

/**
 * A container that cannot build stops server:start, now that the master no longer builds it and
 * every worker would throw in its own start instead (tk-master-loads-no-app-classes).
 */
final class ContainerBuildProbeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/semitexa-build-probe-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/vendor', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    #[Test]
    public function a_build_that_throws_is_reported_with_what_it_printed(): void
    {
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\nthrow new \\RuntimeException('two services claim PaymentGatewayInterface');\n");

        self::assertStringContainsString('two services claim PaymentGatewayInterface', (string) ContainerBuildProbe::failure($this->root));
    }

    /** Review, core#232: what a build writes to STDERR is part of the report. */
    #[Test]
    public function what_a_failed_build_writes_to_stderr_is_reported(): void
    {
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\nfwrite(STDERR, 'Missing configuration: DB_HOST');\nexit(1);\n");

        self::assertStringContainsString('Missing configuration: DB_HOST', (string) ContainerBuildProbe::failure($this->root));
    }

    #[Test]
    public function a_build_that_completes_is_no_failure(): void
    {
        // A stand-in for the project: the probe only asks that the build returns.
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\nnamespace Semitexa\\Core\\Container { final class ContainerFactory { public static function create(): void {} } }\n");

        self::assertNull(ContainerBuildProbe::failure($this->root));
    }

    /** Where a site's code may start no program (disable_functions), the server did not start at all. */
    #[Test]
    public function without_proc_open_the_container_is_built_in_a_fork(): void
    {
        self::assertSame([0, 'builds'], $this->withoutPrograms("<?php\nnamespace Semitexa\\Core\\Container { final class ContainerFactory { public static function create(): void {} } }\n"));

        [$code, $said] = $this->withoutPrograms("<?php\nthrow new \\RuntimeException('two services claim PaymentGatewayInterface');\n");
        self::assertSame(0, $code);
        self::assertStringContainsString('two services claim PaymentGatewayInterface', $said);
        self::assertStringEndsWith('the build exited with code 255; what it printed is above', $said);

        // An entrypoint's own job (`job & exec php server.php`) is this process's child too, and may end first.
        $slow = "<?php\nnamespace Semitexa\\Core\\Container { usleep(400000); final class ContainerFactory { public static function create(): void {} } }\n";
        self::assertSame([0, 'builds'], $this->withoutPrograms($slow, 'true & exec '));
    }

    /** The log of every container is /dev/stdout, and the start asks a shell whether it opens. */
    #[Test]
    public function without_proc_open_a_log_that_is_no_file_is_asked_about_by_its_permissions(): void
    {
        $probe = 'require ' . var_export(\dirname(__DIR__, 3) . '/src/Server/WritableDirectory.php', true) . ';'
            . 'foreach (["/dev/stdout", "/dev/null", "/dev/not-there"] as $path) { echo (int) \Semitexa\Core\Server\WritableDirectory::opensReadWrite($path); }';

        self::assertSame([0, '110'], self::php($probe), 'standard output is the pipe this test reads, as a container\'s is its log driver\'s');

        // A socket is what no open() takes, whatever its permissions.
        [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: self::fail('no socket pair');
        $process = proc_open([PHP_BINARY, '-d', 'disable_functions=proc_open', '-r', $probe], [1 => $theirs], $pipes);
        self::assertIsResource($process);
        fclose($theirs);
        self::assertSame('010', stream_get_contents($ours));
        proc_close($process);
    }

    /** /dev/tty is anyone's by its permissions, and there only for a process with a terminal. */
    #[Test]
    #[RequiresPhpExtension('posix')]
    public function without_proc_open_a_device_is_opened_and_not_judged_by_its_permissions(): void
    {
        $tty = 'require ' . var_export(\dirname(__DIR__, 3) . '/src/Server/WritableDirectory.php', true) . ';'
            . 'posix_setsid(); echo is_writable("/dev/tty") ? "writable " : "", (int) \Semitexa\Core\Server\WritableDirectory::opensReadWrite("/dev/tty");';

        self::assertSame([0, 'writable 0'], self::php($tty));
    }

    /** @return array{int, string} */
    private function withoutPrograms(string $autoload, string $before = ''): array
    {
        file_put_contents($this->root . '/vendor/autoload.php', $autoload);

        return self::php('require ' . var_export(\dirname(__DIR__, 3) . '/src/Server/ContainerBuildProbe.php', true) . ';'
            . 'echo \Semitexa\Core\Server\ContainerBuildProbe::failure(' . var_export($this->root, true) . ') ?? "builds";', $before);
    }

    /** @return array{int, string} the exit code and what was printed, STDERR included */
    private static function php(string $code, string $before = ''): array
    {
        exec($before . implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'disable_functions=proc_open,popen,exec,shell_exec,system,passthru', '-r', $code])) . ' 2>&1', $lines, $exit);

        return [$exit, implode("\n", $lines)];
    }
}
