<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Support\ProjectRoot;

/**
 * What discovery would find in the code of an image, written once when the image is built
 * (`bin/semitexa code:seal`) and read at every start: the class map, the attributes each class
 * carries, and the classes that do not load.
 *
 * {@see DiscoveryFileIndex} cannot do this for an image. It trusts what it remembers of a file only
 * while the file's ctime is the same, and unpacking an image gives every file a new one: each start
 * read and tokenised every source again, and then loaded every class to look for attributes.
 *
 * Read only when SEMITEXA_SEALED_CODE in the process's own environment, never in a project's .env,
 * says that the code does not change after the build, and when the map was made by this PHP from
 * these installed packages. Otherwise discovery walks the tree as it always does. The project's own
 * code, src/, a host may mount into an image built without it: where it is not what the map was made
 * with, the map answers for the packages and a walk reads src/ alone ({@see self::$walk}), unless an
 * answer for a package would be another one with this src/ ({@see self::isOutdone()}). The file lies
 * beside Composer's own maps, since `var` is often a volume.
 *
 * @internal
 */
final class SealedCodeMap
{
    public const string ENV = 'SEMITEXA_SEALED_CODE';

    public const string RELATIVE_FILE = 'vendor/composer/semitexa_code_map.php';

    /** Bump when the shape of the file changes. */
    private const int FORMAT = 2;

    private const array PARTS = ['classMap', 'attributes', 'kinds', 'unloadable', 'notClasses'];

    /** @var array<string, self|null> asked once a root: null where the tree is walked */
    #[WorkerState('The map of a sealed image, keyed by project root; made when the image was built.')]
    private static array $current = [];

    /**
     * @param array<class-string, string>       $classMap   class => file, in the order discovery found them
     * @param array<class-string, list<string>> $attributes class => the attributes it carries, in the same order
     * @param array<string, list<string>>       $kinds      attribute => itself, its parents and interfaces
     * @param array<class-string, string>       $unloadable class => why it does not load
     * @param list<class-string>                $notClasses the interfaces and traits among those with attributes
     * @param list<string>                      $walk       directories the map says nothing of, and a walk reads
     */
    public function __construct(
        public readonly array $classMap,
        public readonly array $attributes,
        public readonly array $kinds,
        public readonly array $unloadable,
        public readonly array $notClasses,
        public readonly array $walk = [],
    ) {}

    public static function current(): ?self
    {
        $root = ProjectRoot::get();
        if (!array_key_exists($root, self::$current)) {
            self::$current[$root] = self::forProjectRoot($root);
            if (self::$current[$root] !== null) {
                spl_autoload_register([self::class, 'load']);
            }
        }

        return self::$current[$root];
    }

    public static function forget(): void
    {
        self::$current = [];
        spl_autoload_unregister([self::class, 'load']);
    }

    /**
     * Asked after Composer's loader, for a class that is not Composer's to find: one of a module under
     * src/modules before its namespace is registered, or one whose file is not where its name says.
     * A walk has loaded both from their files by the time anyone asks for them.
     */
    private static function load(string $class): void
    {
        $map = self::$current[ProjectRoot::get()] ?? null;
        $file = $map === null || isset($map->unloadable[$class]) ? null : $map->classMap[$class] ?? null;
        if ($file !== null) {
            (static function (string $path): void { require_once $path; })($file);
        }
    }

    /** Null where the code is not declared sealed, or no map fits it. */
    public static function forProjectRoot(string $root): ?self
    {
        if (filter_var(getenv(self::ENV), FILTER_VALIDATE_BOOLEAN) !== true) {
            return null;
        }
        $file = $root . '/' . self::RELATIVE_FILE;
        try {
            $stored = is_file($file) ? (static fn (string $path): mixed => include $path)($file) : null;
        } catch (\Throwable $damaged) {
            BootDiagnostics::current()->skip('SealedCodeMap', "{$file} cannot be read, so the code is walked: " . $damaged->getMessage(), $damaged);

            return null;
        }
        if (!is_array($stored) || ($stored['made for'] ?? null) !== self::context($root)) {
            BootDiagnostics::current()->skip('SealedCodeMap', self::ENV . '=1 and ' . ($stored === null ? 'there is no ' : 'other PHP or packages than those of ')
                . "{$file}, so the code is walked. Run code:seal as the last step of the image's build.");

            return null;
        }
        foreach (self::PARTS as $part) {
            if (!is_array($stored[$part] ?? null)) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$file} has no {$part}, so the code is walked. Run code:seal again.");

                return null;
            }
        }
        /** @var array{classMap: array<class-string, string>, attributes: array<class-string, list<string>>, kinds: array<string, list<string>>, unloadable: array<class-string, string>, notClasses: list<class-string>, src?: string, alone?: bool} $stored */
        $map = new self($stored['classMap'], $stored['attributes'], $stored['kinds'], $stored['unloadable'], $stored['notClasses']);
        $own = self::projectDirectories($root);
        if (($stored['src'] ?? null) !== self::contentOf($own)) {
            if (($stored['alone'] ?? null) !== true) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$file} was made with other code in src/, which classes of the packages depended on, so the code is walked. Run code:seal where src/ is empty.");

                return null;
            }
            $map = $map->without($own);
        }
        foreach (array_keys($map->unloadable) as $class) {
            // What was missing at the build may be here now, and the map does not know what the class carries.
            if (self::loads($class, $map->classMap[$class] ?? '')) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$class} did not load when {$file} was made and does now, so the code is walked. Run code:seal where it loads.");

                return null;
            }
        }

        return $map;
    }

    /** @param class-string $class */
    private static function loads(string $class, string $file): bool
    {
        try {
            if (!class_exists($class) && !interface_exists($class, false) && !trait_exists($class, false) && is_file($file)) {
                (static function (string $path): void { require_once $path; })($file);
            }
        } catch (\Throwable) {
            return false;
        }

        return class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false);
    }

    /**
     * Reads the code as it is now, whatever an earlier map said, and writes the map.
     *
     * @throws \RuntimeException when the file cannot be written
     */
    public static function seal(string $root): self
    {
        $file = $root . '/' . self::RELATIVE_FILE;
        if (is_file($file) && !@unlink($file)) {
            throw new \RuntimeException("The old map {$file} could not be removed.");
        }
        ClassDiscovery::resetSharedCache();
        $discovery = new ClassDiscovery();
        // Any attribute: a scan looks at every class, and records the ones that do not load.
        $discovery->findClassesWithAttribute(\Attribute::class);
        /** @var array<class-string, string> $unloadable */
        $unloadable = $discovery->unloadableClasses();
        $attributes = $kinds = $notClasses = [];
        foreach (array_keys($discovery->getClassMap()) as $class) {
            if (isset($unloadable[$class])) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getAttributes() as $attribute) {
                $name = $attribute->getName();
                $attributes[$class][] = $name;
                $kinds[$name] ??= self::kindsOf($name);
            }
            if (isset($attributes[$class]) && !class_exists($class, false)) {
                $notClasses[] = $class;
            }
        }
        $map = new self($discovery->getClassMap(), $attributes, $kinds, $unloadable, $notClasses);
        $own = self::projectDirectories($root);
        $alone = $map->standsAlone($root, $own);
        $php = "<?php\n\n// Written by `bin/semitexa code:seal`. Read when " . self::ENV . "=1.\nreturn " . var_export(
            ['made for' => self::context($root), 'src' => self::contentOf($own), 'alone' => $alone, ...array_intersect_key(get_object_vars($map), array_flip(self::PARTS))],
            true,
        ) . ";\n";
        $temporary = $file . '.' . getmypid();
        if (@file_put_contents($temporary, $php) !== strlen($php) || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException("The map could not be written to {$file}.");
        }

        return $map;
    }

    /** @return list<string> */
    private static function kindsOf(string $attribute): array
    {
        try {
            return class_exists($attribute)
                ? [$attribute, ...array_values(class_parents($attribute) ?: []), ...array_values(class_implements($attribute) ?: [])]
                : [$attribute];
        } catch (\Throwable) {
            // One of an optional part this install lacks: a walk finds it by its name too.
            return [$attribute];
        }
    }

    /**
     * Says of each class that does not load what a walk would have said.
     *
     * @return array<string, string> class => why
     */
    public function reportUnloadable(): array
    {
        foreach ($this->unloadable as $class => $why) {
            BootDiagnostics::current()->skip('ClassDiscovery', str_starts_with($why, 'load error: ')
                ? "Skipping {$class} (load error): " . substr($why, 12)
                : "Skipping {$class}: {$why}");
        }

        return $this->unloadable;
    }

    /** @return list<class-string> the classes, and unless $classesOnly the interfaces and traits, that carry $attribute, or with $instanceof one of its kind */
    public function classesWith(string $attribute, bool $instanceof, bool $classesOnly = false): array
    {
        $attribute = strtolower(ltrim($attribute, '\\'));
        $names = [];
        foreach ($this->kinds as $name => $kinds) {
            if (in_array($attribute, array_map(strtolower(...), $instanceof ? $kinds : [$name]), true)) {
                $names[] = $name;
            }
        }
        if ($names === []) {
            return [];
        }

        $found = array_keys(array_filter($this->attributes, static fn (array $carried): bool => array_intersect($carried, $names) !== []));

        return $classesOnly ? array_values(array_diff($found, $this->notClasses)) : $found;
    }

    /**
     * The classes the map has of a directory Composer maps, in the order a walk of it found them.
     *
     * @return array<class-string, string>|null null where a walk has to read it
     */
    public function classesIn(string $directory): ?array
    {
        return in_array($directory, $this->walk, true)
            ? null
            : array_filter($this->classMap, static fn (string $file): bool => str_starts_with($file, $directory . '/'));
    }

    /**
     * Composer's class map without the files that are not there: the map knows those of the packages.
     *
     * @param array<class-string, string> $classMap
     *
     * @return array<class-string, string>
     */
    public function present(array $classMap): array
    {
        return array_filter(
            $classMap,
            fn (string $file, string $class): bool => ($this->classMap[$class] ?? null) === $file || (self::isIn($this->walk, $file) && is_file($file)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * The part of the whole class map that is not of this one: a walk looks at it.
     *
     * @param array<class-string, string> $classMap
     *
     * @return array<class-string, string>
     */
    public function unknown(array $classMap): array
    {
        return $this->walk === [] ? [] : array_diff_assoc($classMap, $this->classMap);
    }

    /**
     * What this map answered with what a walk of the rest found, in the order of the whole class map.
     *
     * @param list<class-string>          $known
     * @param list<class-string>          $found
     * @param array<class-string, string> $classMap
     *
     * @return list<class-string>
     */
    public function withFound(array $known, array $found, array $classMap): array
    {
        return $found === [] ? $known : array_keys(array_intersect_key($classMap, array_flip([...$known, ...$found])));
    }

    /**
     * Whether the project's code, walked now, makes an answer for a package another one: it declares a
     * class in front of a package's, or an attribute that a class of a package carries. The map is then
     * no longer read, and the caller walks everything.
     *
     * @param array<class-string, string> $classMap what the packages and the project have together
     */
    public function isOutdone(array $classMap): bool
    {
        $carried = array_fill_keys(array_map(strtolower(...), array_keys($this->kinds)), true);
        foreach ($classMap as $class => $file) {
            if (isset($this->classMap[$class]) ? $this->classMap[$class] === $file : !isset($carried[strtolower($class)])) {
                continue;
            }
            BootDiagnostics::current()->skip('SealedCodeMap', "{$file} declares {$class}, which the packages have or carry, so the code is walked.");
            self::$current[ProjectRoot::get()] = null;

            return true;
        }

        return false;
    }

    /**
     * Whether the packages have the same classes, with the same attributes, whatever is in src/: no
     * class of the project stands in front of a package's, is above one, or is an attribute of one.
     *
     * @param list<string> $own
     */
    private function standsAlone(string $root, array $own): bool
    {
        $ours = array_filter($this->classMap, static fn (string $file): bool => self::isIn($own, $file));
        if ($ours === []) {
            return true;
        }
        foreach (array_diff_key($this->classMap, $ours, $this->unloadable) as $class => $file) {
            $above = [...(class_parents($class) ?: []), ...(class_implements($class) ?: []), ...(class_uses($class) ?: [])];
            foreach ($this->attributes[$class] ?? [] as $attribute) {
                $above = [...$above, ...$this->kinds[$attribute]];
            }
            if (array_intersect_key($ours, array_flip($above)) !== []) {
                return false;
            }
        }
        // The packages walked as if src/ were empty: a class the project's stood in front of comes to light.
        ClassDiscovery::resetSharedCache();
        $packages = [];
        foreach (ComposerMaps::psr4($root . '/vendor/composer/autoload_psr4.php') as $mapped) {
            $packages = [...$packages, ...array_diff((array) $mapped, $own)];
        }
        self::$current[ProjectRoot::get()] = new self([], [], [], [], [], $packages);
        $hidden = array_intersect_key((new ClassDiscovery())->getClassMap(), $ours);
        ClassDiscovery::resetSharedCache();

        return $hidden === [];
    }

    /** @param list<string> $directories */
    private function without(array $directories): self
    {
        $kept = array_filter($this->classMap, static fn (string $file): bool => !self::isIn($directories, $file));
        $attributes = array_intersect_key($this->attributes, $kept);

        return new self(
            $kept,
            $attributes,
            array_intersect_key($this->kinds, array_flip(array_merge(...array_values($attributes)))),
            array_intersect_key($this->unloadable, $kept),
            $this->notClasses,
            $directories,
        );
    }

    /** @param list<string> $directories */
    private static function isIn(array $directories, string $file): bool
    {
        return array_any($directories, static fn (string $directory): bool => str_starts_with($file, $directory . '/'));
    }

    /** The paths, the PHP and the installed packages the map was read under. */
    private static function context(string $root): string
    {
        $parts = [(string) self::FORMAT, $root, \PHP_VERSION, implode(',', get_loaded_extensions())];
        foreach (['installed.php', 'autoload_classmap.php', 'autoload_psr4.php'] as $name) {
            $parts[] = (string) @hash_file('xxh128', $root . '/vendor/composer/' . $name);
        }

        return hash('xxh128', implode("\0", $parts));
    }

    /** @return list<string> src/ and what Composer maps in it, as Composer spells it: a link there is read only where it is mapped */
    private static function projectDirectories(string $root): array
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

        return array_values(array_unique($directories));
    }

    /** @param list<string> $directories */
    private static function contentOf(array $directories): string
    {
        $found = [];
        foreach ($directories as $directory) {
            foreach (is_dir($directory) && is_readable($directory) ? ComposerMaps::files($directory) : [] as $path => $file) {
                if ($file->getExtension() === 'php' || $file->getFilename() === 'composer.json') {
                    $found[$path] ??= $path . '=' . @hash_file('xxh128', $path);
                }
            }
        }
        sort($found);

        return hash('xxh128', implode("\0", $found));
    }
}
