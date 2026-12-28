<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

use Semitexa\Core\Support\ProjectRoot;

/**
 * The files under a directory Composer loads classes from, those of a module that is a link among them. Composer goes
 * through a link, so a class of a module linked into src/modules is there by name; a walk that did not go found none of
 * its commands, handlers and listeners, and nothing said so (tk-discovery-does-not-follow-a-linked-module).
 *
 * A module, src/modules/<name>, is the only link taken: one deeper, or anywhere else, is not entered, as it never was.
 *
 * One of these directories that cannot be read is an error: without its classes the application would start, and a
 * sealed map made then would keep it so. One deeper that cannot be read is passed by, a module's as the project's own.
 *
 * @internal
 */
final class SourceFiles
{
    /**
     * @return \Generator<int, \SplFileInfo> under the path each is at, through the module's link where there is one
     * @throws \UnexpectedValueException one of the directories cannot be read, or was taken away before its end
     */
    public static function in(string $directory): \Generator
    {
        foreach ([$directory, ...self::linkedModules($directory)] as $from) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    yield $file;
                }
            }
            if (!is_dir($from)) {
                throw new \UnexpectedValueException("{$from} was taken away while it was read.");
            }
        }
    }

    /** Whether the directory is the other one, or one above it; both by their real paths. */
    public static function holds(string $directory, string $other): bool
    {
        return str_starts_with($other . '/', rtrim($directory, '/') . '/');
    }

    /**
     * Whether the path is of a test's file. Closes the gap where a fixture under packages/<pkg>/tests/Fixtures declares
     * a namespace that says nothing of tests (a PSR-4 violation Composer warns about and still puts in its class map):
     * the namespace would let it through, and no production class lives under /tests/. Either slash.
     */
    public static function areOfTests(string $path): bool
    {
        return str_contains(str_replace('\\', '/', $path), '/tests/');
    }

    /** The same of a file by its real path, whatever link leads there. In the project it is its place there that says so, not where the project stands. */
    public static function leadsToTests(string $real): bool
    {
        $project = (string) realpath(ProjectRoot::get());

        return self::areOfTests(self::holds($project, $real) ? substr($real, \strlen(rtrim($project, '/'))) : $real);
    }

    /**
     * The modules below $directory that are links, by name, so that the same one names a file two of them lead to
     * every time. Left out: one that leads to where the walk comes by itself, up over it or up over the project.
     *
     * @return list<string>
     */
    private static function linkedModules(string $directory): array
    {
        $modules = ProjectRoot::get() . '/src/modules';
        [$walked, $project] = [(string) realpath($directory), (string) realpath(ProjectRoot::get())];
        if (!is_dir($modules) || !self::holds($walked, (string) realpath($modules))) {
            return [];
        }
        $links = [];
        foreach (scandir($modules) ?: [] as $name) {
            $link = "{$modules}/{$name}";
            if (is_link($link) && is_dir($link)) {
                $to = (string) realpath($link);
                if (!self::holds($walked, $to) && !self::holds($to, $walked) && !self::holds($to, $project)) {
                    $links[] = $link;
                }
            }
        }

        return $links;
    }
}
