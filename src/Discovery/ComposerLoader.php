<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

use Composer\Autoload\ClassLoader;
use Semitexa\Core\Attribute\WorkerState;

/**
 * Keeps Composer's loader of a running server in step with the maps on disk.
 *
 * A worker is forked from a master that read the maps when it started, so a class of a later
 * dump-autoload would be unknown to one that starts after it. To read them again gives the worker a
 * copy of its own, 3 MB with every Semitexa package installed: they are read only when they are not
 * the ones the loader has. It is noticed with sealed code; without it discovery reads them anyway.
 *
 * @internal
 */
final class ComposerLoader
{
    private const array MAPS = ['autoload_classmap.php', 'autoload_psr4.php'];

    /** @var array<string, string> project root => the maps the loader has of it, as {@see self::maps()} names them */
    #[WorkerState('Which files of Composer the loader of this process has; the master writes it before the fork.')]
    private static array $loaded = [];

    /**
     * Asked first by the master, before anything takes time: maps older than the process are the ones
     * its loader began with. Every worker inherits the answer and compares.
     *
     * @param int|null $startedAt when this process started; another one only in a test
     */
    public static function catchUp(string $projectRoot, ?int $startedAt = null): void
    {
        $composer = $projectRoot . '/vendor/composer';
        $now = time();
        [$maps, $newest] = self::maps($composer);
        if ($maps === null) {
            return;
        }
        $startedAt ??= is_int($_SERVER['REQUEST_TIME'] ?? null) ? $_SERVER['REQUEST_TIME'] : 0;
        if (!isset(self::$loaded[$projectRoot]) && $newest < $startedAt && self::startedWith($projectRoot)) {
            self::$loaded[$projectRoot] = $maps;
        }
        if ((self::$loaded[$projectRoot] ?? null) === $maps) {
            return;
        }
        unset(self::$loaded[$projectRoot]);
        try {
            $classMap = ComposerMaps::classes($composer . '/autoload_classmap.php');
            $psr4 = ComposerMaps::psr4($composer . '/autoload_psr4.php');
            foreach (spl_autoload_functions() as $loader) {
                if (!is_array($loader) || !($loader[0] instanceof ClassLoader)) {
                    continue;
                }
                $loader[0]->addClassMap($classMap);
                foreach ($psr4 as $namespace => $directories) {
                    $loader[0]->addPsr4($namespace, $directories);
                }
                break;
            }
        } catch (\Throwable) {
            // Best effort: a map that a dump is writing right now must not stop a worker.
            return;
        }
        if ($newest < $now) {
            // One written this very second may be written again within it, and nothing would tell.
            self::$loaded[$projectRoot] = $maps;
        }
    }

    /** Whether the loader this process began with is the one of $projectRoot. */
    private static function startedWith(string $projectRoot): bool
    {
        $vendor = realpath($projectRoot . '/vendor');
        foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $registered) {
            if ($vendor !== false && realpath($registered) === $vendor) {
                return true;
            }
        }

        return false;
    }

    /** @return array{string|null, int} what tells these maps from others, null without a class map; when the newest was written */
    private static function maps(string $composer): array
    {
        $said = [];
        $newest = 0;
        foreach (self::MAPS as $name) {
            clearstatcache(true, $composer . '/' . $name);
            $stat = @stat($composer . '/' . $name);
            if ($stat === false) {
                if ($said === []) {
                    return [null, 0];
                }
                $said[] = 'none';
                continue;
            }
            // The change time too: an unpacked or copied file may carry any time of writing.
            $said[] = implode('-', [$stat['ino'], $stat['size'], $stat['mtime'], $stat['ctime']]);
            $newest = max($newest, $stat['mtime'], $stat['ctime']);
        }

        return [implode('|', $said), $newest];
    }
}
