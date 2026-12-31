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
    private const NO_PROGRAMS = ['-d', 'disable_functions=proc_open,popen,exec,shell_exec,system,passthru'];

    /** A stand-in for the project: the probe only asks that the build returns. */
    private const BUILDS = "<?php\nnamespace Semitexa\\Core\\Container { final class ContainerFactory { public static function create(): void {} } }\n";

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

    // verify:accept-test-change the build runs in a fork of this very process now, so every case asks from a php of its own; the same is asserted, and how the build ended as well
    #[Test]
    public function a_build_that_throws_is_reported_with_what_it_printed(): void
    {
        $throws = "throw new \\RuntimeException('two services claim PaymentGatewayInterface');";
        foreach (['in the build' => str_replace('create(): void {}', "create(): void { {$throws} }", self::BUILDS), 'before it' => "<?php\n{$throws}\n"] as $where => $autoload) {
            [$code, $said] = $this->probe($autoload, ['-d', 'display_errors=0']);

            self::assertSame(0, $code, $where);
            self::assertStringContainsString('two services claim PaymentGatewayInterface', $said, $where);
            self::assertStringEndsWith('the build exited with code 255; what it printed is above', $said, $where);
        }
    }

    /** Review, core#232: what a build writes to STDERR is part of the report. */
    #[Test]
    public function what_a_failed_build_writes_to_stderr_is_reported(): void
    {
        self::assertSame(
            [0, 'Missing configuration: DB_HOST; the build exited with code 1; what it printed is above'],
            $this->probe("<?php\nfwrite(STDERR, 'Missing configuration: DB_HOST; ');\nexit(1);\n"),
        );
    }

    /** Review, core#380: `echo` writes to STDOUT, which a host may keep elsewhere than the refusal. */
    #[Test]
    public function what_a_failed_build_echoes_is_on_stderr_too(): void
    {
        self::assertSame([0, 'Missing DB_HOST'], $this->probe("<?php\necho 'Missing DB_HOST';\nexit(1);\n", streams: '2>&1 >/dev/null'));
    }

    /** PHP drops its buffers then, and what goes to STDOUT is not above the refusal. */
    #[Test]
    public function a_build_that_runs_out_of_memory_says_so_on_stderr(): void
    {
        [$code, $said] = $this->probe("<?php\necho 'Building; ';\nini_set('memory_limit', '8M');\nstr_repeat('x', 64 << 20);\n", streams: '2>&1 >/dev/null');

        self::assertSame(0, $code);
        self::assertStringStartsWith('Building; ', $said);
        self::assertStringContainsString('Allowed memory size of 8388608 bytes exhausted', $said);
    }

    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function a_build_that_was_ended_is_a_failure_and_a_signal_to_the_server_is_none(): void
    {
        self::assertSame([0, 'half; the build was ended by signal 9; what it printed is above'], $this->probe("<?php\necho 'half; ';\nposix_kill(getmypid(), SIGKILL);\n"));
        self::assertSame([0, 'the process that built the container was lost'], $this->probe(self::BUILDS, around: 'pcntl_signal(SIGCHLD, SIG_IGN);'));

        // `server:reload` during a start: the waiting ends, the build goes on.
        $signals = str_replace('final class', 'posix_kill(posix_getppid(), SIGUSR1); usleep(300000); final class', self::BUILDS);
        self::assertSame([0, 'builds'], $this->probe($signals, around: 'pcntl_signal(SIGUSR1, static fn () => null, false);'));
    }

    #[Test]
    public function a_build_that_completes_is_no_failure(): void
    {
        self::assertSame([0, 'builds'], $this->probe(self::BUILDS));

        // An entrypoint's own job (`job & exec php server.php`) is this process's child too, and may end first.
        self::assertSame([0, 'builds'], $this->probe(str_replace('final class', 'usleep(400000); final class', self::BUILDS), before: 'true & exec '));
    }

    /** Where a site's code may start no program (disable_functions), the server did not start at all. */
    #[Test]
    public function a_site_that_may_start_no_program_is_asked_as_well(): void
    {
        self::assertSame([0, 'builds'], $this->probe(self::BUILDS, self::NO_PROGRAMS));
        self::assertStringEndsWith('the build exited with code 1; what it printed is above', $this->probe("<?php\nexit(1);\n", self::NO_PROGRAMS)[1]);
    }

    /** A build in a `php` of its own compiled all the code for nobody, and the first worker did it again. */
    #[Test]
    #[RequiresPhpExtension('Zend OPcache')]
    public function what_the_build_compiled_is_there_for_the_workers(): void
    {
        file_put_contents($this->root . '/service.php', "<?php\nreturn 1;\n");
        // A file written in the last two seconds is left out of OPcache otherwise.
        $opcache = ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0'];
        $cached = 'echo (int) opcache_is_script_cached(' . var_export($this->root . '/service.php', true) . ');';

        self::assertSame([0, '0builds1'], $this->probe(str_replace('namespace Semitexa\Core\Container {', 'namespace Semitexa\Core\Container { require __DIR__ . "/../service.php";', self::BUILDS), $opcache, around: $cached));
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

    /**
     * @param list<string> $options of php
     * @param string $around said before the build and after it
     * @param string $streams what the shell reads of them
     *
     * @return array{int, string}
     */
    private function probe(string $autoload, array $options = [], string $before = '', string $around = '', string $streams = '2>&1'): array
    {
        file_put_contents($this->root . '/vendor/autoload.php', $autoload);

        return self::php($around . 'require ' . var_export(\dirname(__DIR__, 3) . '/src/Server/ContainerBuildProbe.php', true) . ';'
            . 'echo \Semitexa\Core\Server\ContainerBuildProbe::failure(' . var_export($this->root, true) . ') ?? "builds";' . $around, $before, $options, $streams);
    }

    /**
     * @param list<string> $options of php
     *
     * @return array{int, string} the exit code and what was printed, STDERR included unless $streams says otherwise
     */
    private static function php(string $code, string $before = '', array $options = self::NO_PROGRAMS, string $streams = '2>&1'): array
    {
        exec($before . implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, ...$options, '-r', $code])) . ' ' . $streams, $lines, $exit);

        return [$exit, implode("\n", $lines)];
    }
}
