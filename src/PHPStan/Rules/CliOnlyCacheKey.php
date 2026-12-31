<?php

declare(strict_types=1);

namespace Semitexa\Core\PHPStan\Rules;

use PHPStan\Analyser\ResultCache\ResultCacheMetaExtension;

/**
 * Starts PHPStan's result cache anew when a #[CliOnly] comes or goes.
 *
 * What CliOnlyRule says of a class depends on the marks of others, and PHPStan
 * keeps no attributes of an interface: after a contract was marked, as the rule
 * asks, a second run still said it was not (review, semitexa-core#376).
 *
 * Any change of a file that names the attribute starts it anew, by whatever
 * name it is imported there. There are a few such files in a project.
 */
final class CliOnlyCacheKey implements ResultCacheMetaExtension
{
    /** @param list<string> $analysedPaths */
    public function __construct(private readonly array $analysedPaths) {}

    public function getKey(): string
    {
        return 'semitexa.cliOnly';
    }

    public function getHash(): string
    {
        $named = [];
        foreach ($this->analysedPaths as $path) {
            foreach (is_dir($path) ? self::phpFiles($path) : [$path] as $file) {
                $code = file_get_contents($file);
                if ($code === false) {
                    throw new \RuntimeException("{$file} could not be read, so nothing is known of the #[CliOnly] marks in it.");
                }
                if (stripos($code, 'CliOnly') !== false) {
                    $named[] = $file . ' ' . hash('xxh128', $code);
                }
            }
        }
        sort($named);

        return hash('xxh128', implode("\n", $named));
    }

    /** @return iterable<string> */
    private static function phpFiles(string $directory): iterable
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            // Links as PHPStan follows them.
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
            static fn (\SplFileInfo $file): bool => $file->isDir()
                ? !in_array($file->getFilename(), ['vendor', 'node_modules', 'var'], true)
                : $file->getExtension() === 'php',
        ));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                yield $file->getPathname();
            }
        }
    }
}
