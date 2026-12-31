<?php

declare(strict_types=1);

namespace Semitexa\Core\Queue;

use Semitexa\Core\Environment;
use Semitexa\Core\Support\ProjectRoot;

/**
 * Tells a worker that is not running that there is work for it.
 *
 * With WORKER_ON_DEMAND no php waits in the worker container: its shell starts
 * the command every so many seconds, and at once when the file named here is
 * there. The shell takes the file away before it starts the command, so work
 * that comes while the command runs starts it again. Whatever wakes workers in
 * another way (a host that runs a container for each command) can look at the
 * same files.
 */
final class WorkWaits
{
    /** Relative to the project; docker-compose.worker.yml of the scaffold looks here. */
    public const DIRECTORY = 'var/run/work';

    /**
     * Call it when the work can be seen: after the commit, not inside the transaction.
     *
     * @param string $command the worker command that takes the work, as worker:processes lists it ("media:work")
     */
    public static function for(string $command): void
    {
        if ((int) Environment::getEnvValue('WORKER_ON_DEMAND', '0') < 1) {
            return;
        }
        $directory = ProjectRoot::get() . '/' . self::DIRECTORY;
        // Failed, the work waits for the next look at it, which comes anyway.
        if (is_dir($directory) || @mkdir($directory, 0o775, true) || is_dir($directory)) {
            @touch($directory . '/' . self::file($command));
        }
    }

    /** "media:work" => "media-work": a colon is no part of a file name everywhere. */
    public static function file(string $command): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_.]+/', '-', $command);
    }
}
