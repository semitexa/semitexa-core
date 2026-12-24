<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

/**
 * Composer's own maps as they are on disk now, with what is not a class or a directory left out.
 *
 * @internal
 */
final class ComposerMaps
{
    /**
     * @return array<class-string, string>
     */
    public static function classes(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $loaded = require $path;
        if (!is_array($loaded)) {
            return [];
        }

        $classMap = [];
        foreach ($loaded as $className => $filePath) {
            if (is_string($className) && is_string($filePath)) {
                /** @var class-string $className */
                $classMap[$className] = $filePath;
            }
        }

        return $classMap;
    }

    /**
     * @return array<string, list<string>|string>
     */
    public static function psr4(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $loaded = require $path;
        if (!is_array($loaded)) {
            return [];
        }

        $psr4Map = [];
        foreach ($loaded as $namespace => $dirs) {
            if (!is_string($namespace)) {
                continue;
            }

            if (is_string($dirs)) {
                $psr4Map[$namespace] = $dirs;
                continue;
            }

            if (!is_array($dirs)) {
                continue;
            }

            $normalizedDirs = array_values(array_filter($dirs, static fn (mixed $dir): bool => is_string($dir)));
            $psr4Map[$namespace] = $normalizedDirs;
        }

        return $psr4Map;
    }

    /**
     * The files a walk of a mapped directory reads. It goes into the directory itself where that is a
     * link, and into no link below it.
     *
     * @param list<string> $passed the directories it did not go into: the links, and what it may not list
     *
     * @return \Generator<string, \SplFileInfo> path => file
     */
    public static function files(string $directory, array &$passed = []): \Generator
    {
        $tree = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
            \RecursiveIteratorIterator::CATCH_GET_CHILD,
        );
        foreach ($tree as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                yield $file->getPathname() => $file;
            } elseif ($file instanceof \SplFileInfo && $file->isDir() && ($file->isLink() || !$file->isReadable())) {
                $passed[] = $file->getPathname();
            }
        }
    }
}
