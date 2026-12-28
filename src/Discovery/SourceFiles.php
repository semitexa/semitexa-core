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
     * to one that holds that directory or the link, which would lead round, or through the whole project. Links are
     * taken in the order of their paths, whatever order the file system lists them in: of two that lead to one file,
     * the same one names it every time.
     *
     * @return \Generator<int, \SplFileInfo> under the path each was met at
     */
    public static function in(string $directory): \Generator
    {
        $walked = realpath($directory);
        $links = [];
        foreach (self::walk($directory) as $file) {
            if ($file->isFile()) {
                yield $file;
            } elseif ($file->isDir()) {
                $links[] = $file->getPathname();
            }
        }
        $taken = [];
        $met = [];
        while ($links !== []) {
            sort($links, SORT_STRING);
            $link = array_shift($links);
            $to = realpath($link);
            if ($to !== false && (isset($taken[$to]) || $walked === false || self::holds($walked, $to) || self::holds($to, $walked) || self::holds($to, (string) realpath(\dirname($link))))) {
                continue;
            }
            $taken[(string) $to] = true;
            try {
                $files = self::walk($link);
            } catch (\UnexpectedValueException $failure) {
                // Taken away, or closed, since it was met: the rest is still to be found, and this is said.
                BootDiagnostics::current()->skip('ClassDiscovery', "{$link} leads to a directory that cannot be read, so no class in it is found: " . $failure->getMessage(), $failure);
                continue;
            }
            foreach ($files as $file) {
                if (!$file->isFile()) {
                    $links = $file->isDir() ? [...$links, $file->getPathname()] : $links;
                    continue;
                }
                $real = $file->getRealPath();
                if ($real !== false && !isset($met[$real])) {
                    $met[$real] = true;
                    yield $file;
                }
            }
        }
    }

    /** Whether the directory is the other one, or one above it; both by their real paths. */
    public static function holds(string $directory, string $other): bool
    {
        return str_starts_with($other . '/', rtrim($directory, '/') . '/');
    }

    /**
     * The files, and the links to directories: the iterator does not enter one, and gives it among the files.
     *
     * @return \Traversable<mixed, \SplFileInfo>
     * @throws \UnexpectedValueException at once, when the directory cannot be opened
     */
    private static function walk(string $directory): \Traversable
    {
        /** @var \Traversable<mixed, \SplFileInfo> $files */
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);

        return $files;
    }
}
