<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

/**
 * Builds the container once in a separate PHP process, so the master can refuse to start a server
 * whose workers could never boot (tk-master-loads-no-app-classes).
 *
 * The master used to build the container itself, and a container that could not build (an
 * ambiguous contract, a bad environment) threw there: server:start failed. Since the master loads
 * no application class, every worker builds its own, and the same fault would throw in every
 * WorkerStart and respawn forever (Fable's review, 13.11). The build runs in a child process
 * so the master still loads nothing of it.
 */
final class ContainerBuildProbe
{
    /** Null when the container builds; otherwise what the failed build printed. */
    public static function failure(string $projectRoot): ?string
    {
        // Switched off (disable_functions) where a site's code must start no program of its own.
        if (!function_exists('proc_open')) {
            return self::failureInFork($projectRoot);
        }
        $script = sprintf(
            'require %s; \Semitexa\Core\Container\ContainerFactory::create();',
            var_export($projectRoot . '/vendor/autoload.php', true),
        );
        // Errors to stdout, and stderr into a file read after the build: one pipe, so no deadlock,
        // and what a build writes to STDERR is kept (review, core#232).
        // No temp file (a full or read-only /tmp) loses only what a failed build writes to STDERR;
        // it must not refuse a server whose container builds (Fable's review, core#232).
        $stderr = tempnam(sys_get_temp_dir(), 'semitexa-build-probe-');
        $stderr = $stderr === false ? '/dev/null' : $stderr;
        // @phpstan-ignore semitexa.cliOnly (the server's own start, before it takes a request)
        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=stdout', '-d', 'log_errors=0', '-r', $script],
            [1 => ['pipe', 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            $projectRoot,
        );
        if (!is_resource($process)) {
            if ($stderr !== '/dev/null') {
                @unlink($stderr);
            }

            return 'could not start a PHP process to build the container';
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);
        if ($stderr !== '/dev/null') {
            $output .= (string) @file_get_contents($stderr);
            @unlink($stderr);
        }
        if ($code === 0) {
            return null;
        }

        return trim($output) !== '' ? trim($output) : "the build exited with code {$code}";
    }

    /**
     * The same build in a fork of this process, which starts no program; the master still loads
     * nothing of it. The fork prints to this process's own STDERR, so what went wrong stands
     * right above the refusal: no pipe between the two, none to wait on for ever.
     */
    private static function failureInFork(string $projectRoot): ?string
    {
        // @phpstan-ignore semitexa.cliOnly (the server's own start, before it takes a request)
        $process = new \Swoole\Process(static function () use ($projectRoot): void {
            ini_set('display_errors', 'stderr');
            ini_set('log_errors', '0');
            require $projectRoot . '/vendor/autoload.php';
            \Semitexa\Core\Container\ContainerFactory::create();
        }, false, 0, false);
        $pid = $process->start();
        if (!is_int($pid)) {
            return 'could not start a process to build the container';
        }
        do {
            // Any child of this process answers: a job the entrypoint left behind (`job & exec php server.php`) is not the build.
            $ended = \Swoole\Process::wait();
        } while (is_array($ended) && ($ended['pid'] ?? null) !== $pid);
        ['pid' => $which, 'code' => $code, 'signal' => $signal] = is_array($ended) ? $ended : ['pid' => null, 'code' => null, 'signal' => null];
        if ($which !== $pid || !is_int($code) || !is_int($signal)) {
            return 'the process that built the container was lost';
        }

        return match (true) {
            $signal !== 0 => "the build was ended by signal {$signal}; what it printed is above",
            $code !== 0 => "the build exited with code {$code}; what it printed is above",
            default => null,
        };
    }
}
