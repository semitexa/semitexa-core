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
 * sealed map made then would keep it so. One deeper that cannot be read is passed by, a module's as the project's own,
 * and the boot diagnostics name it (tk-discovery-passes-by-a-closed-directory).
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
            yield from self::below($from);
            if (!is_dir($from)) {
                throw new \UnexpectedValueException("{$from} was taken away while it was read.");
            }
            if (!is_executable($from)) { // its names may be listed all the same, and none of them is known for a file
                throw new \UnexpectedValueException("{$from} cannot be entered.");
            }
        }
    }

    /**
     * @return \Generator<int, \SplFileInfo>
     * @throws \UnexpectedValueException $directory itself cannot be listed
     */
    private static function below(string $directory): \Generator
    {
        /** @var \SplFileInfo $file */
        foreach (new \FilesystemIterator($directory) as $file) {
            if ($file->isFile()) {
                yield $file;
            } elseif ($file->isDir() && !$file->isLink()) {
                try {
                    yield from self::below($file->getPathname());
                } catch (\UnexpectedValueException) {
                    self::passedBy($file->getPathname());
                }
            } elseif (!is_executable($directory)) {
                self::passedBy($directory);
            }
        }
    }

    /** Says so of a directory that is there; one deleted since it was listed has no classes to miss. */
    private static function passedBy(string $directory): void
    {
        clearstatcache(true, $directory);
        if (is_dir($directory)) {
            self::warnOnce("{$directory} cannot be read, so the classes in it are not found.");
        }
    }

    /** One place may be under several of Composer's directories (App\ in src, App\Shop\ in src/Shop): it is named once in a start. */
    public static function warnOnce(string $message): void
    {
        $start = BootDiagnostics::current();
        if (!array_any($start->getWarnings(), static fn (BootWarning $said): bool => $said->message === $message)) {
            $start->skip('ClassDiscovery', $message);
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
     * the namespace would let it through, and no production class lives under /tests/.
     *
     * By where the links on its way lead as well: src/Shown.php may be a package's tests/Fixtures/Shown.php, and a link
     * kept there may lead out of it. Not so for a package linked into vendor/ from outside the project, which may stand
     * under any directory there.
     */
    public static function areOfTests(string $path): bool
    {
        $real = (string) realpath($path);
        if ($real === $path || self::lieInTests($path)) {
            return self::lieInTests($path);
        }
        $inVendor = str_starts_with((string) self::inProject($path), '/vendor/');
        foreach ([$real, realpath(dirname($path)) . '/'] as $place) {
            if (self::lieInTests($place) && !($inVendor && self::inProject($place) === null)) {
                return true;
            }
        }

        return false;
    }

    /** By the path alone, either slash. In the project it is the file's place there that says so, not where the project stands. */
    private static function lieInTests(string $path): bool
    {
        return str_contains(self::inProject($path) ?? str_replace('\\', '/', $path), '/tests/');
    }

    /** The path from the project's root, or null of one outside. */
    private static function inProject(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        foreach ([ProjectRoot::get(), (string) realpath(ProjectRoot::get())] as $project) {
            if (self::holds($project, $path)) {
                return substr($path, \strlen(rtrim($project, '/')));
            }
        }

        return null;
    }

    /**
     * The modules below $directory that are links, by name, so that the same one names a file two of them lead to
     * every time. Left out: one that leads to where the walk comes by itself, up over it or up over the project. And one
     * that leads among tests, whatever its files are links to: that is said, as it may be a module that stands there.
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
                if (self::lieInTests($to . '/')) {
                    BootDiagnostics::current()->skip('ClassDiscovery', "The module {$link} leads to {$to}, a directory of tests, so its classes are not found.");
                } elseif (!self::holds($walked, $to) && !self::holds($to, $walked) && !self::holds($to, $project)) {
                    $links[] = $link;
                }
            }
        }

        return $links;
    }
}
