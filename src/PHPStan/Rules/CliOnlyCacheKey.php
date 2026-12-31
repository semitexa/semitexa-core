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
        $marked = [];
        foreach ($this->analysedPaths as $path) {
            foreach (is_dir($path) ? self::phpFiles($path) : [$path] as $file) {
                // By its short name, by its whole one, or behind another attribute.
                if (preg_match('/#\[[^\]]*\bCliOnly\b/', (string) @file_get_contents($file)) === 1) {
                    $marked[] = $file;
                }
            }
        }
        sort($marked);

        return hash('xxh128', implode("\n", $marked));
    }

    /** @return iterable<string> */
    private static function phpFiles(string $directory): iterable
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => $file->isDir()
                ? !in_array($file->getFilename(), ['vendor', 'node_modules', 'var'], true)
                : $file->getExtension() === 'php',
        ), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                yield $file->getPathname();
            }
        }
    }
}
