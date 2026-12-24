<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

/**
 * The project's own code, src/: what a host may mount into an image after {@see SealedCodeMap} was made.
 *
 * @internal
 */
final class ProjectCode
{
    /** The files Composer takes classes from. */
    private const array SOURCES = ['php', 'inc'];

    /** @param list<string> $directories */
    private function __construct(private readonly array $directories) {}

    /** src/ and what Composer maps in it, as Composer spells it: a link there is read only where it is mapped. */
    public static function of(string $root): self
    {
        $src = (realpath($root) ?: $root) . '/src';
        $directories = [$src];
        foreach (ComposerMaps::psr4($root . '/vendor/composer/autoload_psr4.php') as $mapped) {
            foreach ((array) $mapped as $directory) {
                if (str_starts_with($directory . '/', $src . '/') || str_starts_with(realpath($directory) . '/', $src . '/')) {
                    $directories[] = $directory;
                }
            }
        }

        return new self(array_values(array_unique($directories)));
    }

    /** Whether a file is in it, by the path Composer has for it. */
    public function has(string $file): bool
    {
        return array_any($this->directories, static fn (string $directory): bool => str_starts_with($file, $directory . '/'));
    }

    /** Of all a class or a module is read from; null where a directory cannot be listed, and nobody knows. */
    public function hash(): ?string
    {
        $found = [];
        foreach ($this->files() as $path => $file) {
            if ($file->isDir()) {
                return null;
            }
            if (in_array($file->getExtension(), self::SOURCES, true) || $file->getFilename() === 'composer.json') {
                $found[] = $path . '=' . @hash_file('xxh128', $path);
            }
        }
        sort($found);

        return hash('xxh128', implode("\0", $found));
    }

    /**
     * Which file declares one of these classes, or may. It reads the text, in a fifth of the time the tokens
     * take, so a name in a comment counts as well: that costs a walk, and no answer is wrong. It only looks
     * ahead of each keyword, since the word before a declaration may be the end of a comment.
     *
     * @param array<string, mixed> $names in lower case
     *
     * @return string|null the file and what it does, in words
     */
    public function declares(array $names): ?string
    {
        $gap = '(?>\s+|/\*.*?\*/|(?://|\#)[^\r\n]*[\r\n])';
        $name = '[a-z_\x80-\xff][a-z0-9_\x80-\xff]*';
        foreach ($this->files() as $path => $file) {
            if (!$file->isDir() && !in_array($file->getExtension(), self::SOURCES, true)) {
                continue;
            }
            $source = @file_get_contents($path);
            if ($source === false) {
                return "{$path} cannot be read";
            }
            if (stripos($source, 'class_alias') !== false
                || preg_match_all("~\\bnamespace\\b(?={$gap}*+(?:({$name}(?:\\\\{$name})*)|\\{))~is", $source, $namespaces) === false
                || preg_match_all("~\\b(?:class|interface|trait|enum)(?={$gap}++({$name}))~is", $source, $declared) === false
            ) {
                return "{$path} may declare any class (class_alias)";
            }
            foreach (array_unique(['', ...$namespaces[1]]) as $namespace) {
                foreach ($declared[1] as $class) {
                    $class = ltrim($namespace . '\\' . $class, '\\');
                    if (isset($names[strtolower($class)])) {
                        return "{$path} declares {$class}, which the packages have or ask for";
                    }
                }
            }
        }

        return null;
    }

    /**
     * Every file there is, a link to a directory followed: a walk does not go through one, and Composer does.
     * A directory that cannot be listed stands for the files in it.
     *
     * @return \Generator<string, \SplFileInfo> each once, though one directory may be in another
     */
    public function files(): \Generator
    {
        $seen = [];
        $directories = $this->directories;
        while (($directory = array_shift($directories)) !== null) {
            if (is_dir($directory) && !is_readable($directory)) {
                yield $directory => new \SplFileInfo($directory);
                continue;
            }
            $passed = [];
            foreach (is_dir($directory) ? ComposerMaps::files($directory, $passed) : [] as $path => $file) {
                if (!isset($seen[$path])) {
                    $seen[$path] = true;
                    yield $path => $file;
                }
            }
            foreach ($passed as $link) {
                $target = (string) realpath($link);
                if (!isset($seen[$target])) {
                    $seen[$target] = true;
                    $directories[] = $link;
                }
            }
        }
    }
}
