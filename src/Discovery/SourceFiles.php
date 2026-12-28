<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

/**
 * The files under a directory Composer loads classes from, those behind a link to a directory too. Composer goes
 * through a link, so a class of a module linked into src/modules is there by name; a walk that did not go found none of
 * its commands, handlers and listeners, and nothing said so (tk-discovery-does-not-follow-a-linked-module).
 *
 * @internal
 */
final class SourceFiles
{
    /**
     * A link is taken once, and only where the walk would not come by itself: not into the directory it walks, and not
     * to one that holds that directory or the link, which would lead round, or through the whole project.
     *
     * @return \Generator<int, \SplFileInfo> under the path each was met at
     */
    public static function in(string $directory): \Generator
    {
        $walked = realpath($directory);
        $taken = [];
        $directories = [$directory];
        while (($next = array_shift($directories)) !== null) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($next, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $file) {
                if (!$file instanceof \SplFileInfo) {
                    continue;
                }
                if ($file->isFile()) {
                    yield $file;
                    continue;
                }
                // The iterator does not enter a link to a directory: it comes here, among the files.
                $to = $file->isDir() && $file->isReadable() ? $file->getRealPath() : false;
                $from = realpath($file->getPath());
                if ($to === false || $from === false || $walked === false || isset($taken[$to])
                    || self::holds($walked, $to) || self::holds($to, $walked) || self::holds($to, $from)) {
                    continue;
                }
                $taken[$to] = true;
                $directories[] = $file->getPathname();
            }
        }
    }

    /** Whether the directory is the other one, or one above it. */
    private static function holds(string $directory, string $other): bool
    {
        return str_starts_with($other . '/', rtrim($directory, '/') . '/');
    }
}
