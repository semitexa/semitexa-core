<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

/**
 * Builds the container once in a fork, so the master can refuse to start a server whose workers
 * could never boot (tk-master-loads-no-app-classes).
 *
 * The master used to build the container itself, and a container that could not build (an
 * ambiguous contract, a bad environment) threw there: server:start failed. Since the master loads
 * no application class, every worker builds its own, and the same fault would throw in every
 * WorkerStart and respawn forever (Fable's review, 13.11).
 *
 * A fork and no `php` of its own: the master still loads nothing of the build, but shares its
 * OPcache, so the workers find compiled what the build compiled (the first page of a new container
 * 987-1455 -> 765-1155 ms, tk-build-probe-keeps-what-it-compiled). And it starts no program, which
 * the site's own image forbids.
 */
final class ContainerBuildProbe
{
    /**
     * Null when the container builds; otherwise how the build ended. What it printed stands on this
     * process's STDERR, right above the refusal: no pipe between the two, none to wait on for ever.
     */
    public static function failure(string $projectRoot): ?string
    {
        // @phpstan-ignore semitexa.cliOnly (the server's own start, before it takes a request)
        $process = new \Swoole\Process(static function () use ($projectRoot): void {
            // What it prints is told of a build that fails; the workers print it again themselves.
            ob_start(static function (string $printed, int $phase): string {
                if (($phase & PHP_OUTPUT_HANDLER_CLEAN) === 0) {
                    fwrite(STDERR, $printed);
                }

                return '';
            });
            ini_set('display_errors', 'stdout'); // into that buffer
            ini_set('log_errors', '0');
            require $projectRoot . '/vendor/autoload.php';
            \Semitexa\Core\Container\ContainerFactory::create();
            ob_end_clean();
        }, false, 0, false);
        $pid = $process->start();
        if (!is_int($pid)) {
            return 'could not start a process to build the container';
        }
        do {
            // Any child of this process answers: a job the entrypoint left behind (`job & exec php server.php`) is not the
            // build. And a signal to this process ends the waiting, not the build.
            $ended = \Swoole\Process::wait();
        } while (is_array($ended) ? ($ended['pid'] ?? null) !== $pid : \Swoole\Process::kill($pid, 0));
        ['pid' => $which, 'code' => $code, 'signal' => $signal] = is_array($ended) ? $ended : ['pid' => null, 'code' => null, 'signal' => null];
        if ($which !== $pid || !is_int($code) || !is_int($signal)) {
            return 'the process that built the container was lost';
        }

        return match (true) {
            $signal !== 0 => "the build was ended by signal {$signal}",
            $code !== 0 => "the build exited with code {$code}; what it printed is above",
            default => null,
        };
    }
}
