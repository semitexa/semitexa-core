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
 * these installed packages and this src/, which a host may mount into an image built without it.
 * Otherwise discovery walks the tree as it always does. The file lies beside Composer's own maps,
 * since `var` is often a volume.
 *
 * @internal
 */
final class SealedCodeMap
{
    public const string ENV = 'SEMITEXA_SEALED_CODE';

    public const string RELATIVE_FILE = 'vendor/composer/semitexa_code_map.php';

    /** Bump when the shape of the file changes. */
    private const int FORMAT = 2;

    private const array PARTS = ['classMap', 'attributes', 'kinds', 'unloadable', 'notClasses', 'others'];

    /** Composer's class map has files of these three kinds, and its namespaces have the first. */
    private const array SOURCES = ['php', 'inc', 'hh'];

    /** @var array<string, self|null> asked once a root: null where the tree is walked */
    #[WorkerState('The map of a sealed image, keyed by project root; made when the image was built.')]
    private static array $current = [];

    /** @var array<string, string>|null what {@see self::load()} can load, the names in lower case */
    private ?array $files = null;

    /**
     * @param array<class-string, string>       $classMap   class => file, in the order discovery found them
     * @param array<class-string, list<string>> $attributes class => the attributes it carries, in the same order
     * @param array<string, list<string>>       $kinds      attribute => itself, its parents and interfaces
     * @param array<class-string, string>       $unloadable class => why it does not load
     * @param list<class-string>                $notClasses the interfaces and traits among those with attributes
     * @param array<class-string, string>       $others     what the same files declare beside the class discovery has of each
     */
    public function __construct(
        public readonly array $classMap,
        public readonly array $attributes,
        public readonly array $kinds,
        public readonly array $unloadable,
        public readonly array $notClasses,
        public readonly array $others,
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
     * src/modules before its namespace is registered, one whose file is not where its name says, or one
     * asked for in another case. A walk has loaded them all from their files by the time anyone asks.
     */
    private static function load(string $class): void
    {
        $file = (self::$current[ProjectRoot::get()] ?? null)?->fileOf($class);
        if ($file !== null) {
            (static function (string $path): void { require_once $path; })($file);
        }
    }

    private function fileOf(string $class): ?string
    {
        if (isset($this->classMap[$class])) {
            return isset($this->unloadable[$class]) ? null : $this->classMap[$class];
        }
        $this->files ??= array_change_key_case(array_diff_key($this->classMap, $this->unloadable) + $this->others);

        return $this->files[strtolower($class)] ?? null;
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
            $fits = is_array($stored) && ($stored['made for'] ?? null) === self::context($root);
        } catch (\Throwable $failure) {
            BootDiagnostics::current()->skip('SealedCodeMap', "{$file} cannot be used, so the code is walked: " . $failure->getMessage(), $failure);

            return null;
        }
        if (!$fits) {
            BootDiagnostics::current()->skip('SealedCodeMap', self::ENV . '=1 and ' . ($stored === null ? 'there is no ' : 'other code in src/, PHP or packages than those of ')
                . "{$file}, so the code is walked. Run code:seal as the last step of the image's build.");

            return null;
        }
        foreach (self::PARTS as $part) {
            if (!is_array($stored[$part] ?? null)) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$file} has no {$part}, so the code is walked. Run code:seal again.");

                return null;
            }
        }
        /** @var array{classMap: array<class-string, string>, attributes: array<class-string, list<string>>, kinds: array<string, list<string>>, unloadable: array<class-string, string>, notClasses: list<class-string>, others: array<class-string, string>} $stored */
        $map = new self($stored['classMap'], $stored['attributes'], $stored['kinds'], $stored['unloadable'], $stored['notClasses'], $stored['others']);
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
     * @throws \RuntimeException when a file or a directory of src/ cannot be read, or the map cannot be written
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
        $map = new self($discovery->getClassMap(), $attributes, $kinds, $unloadable, $notClasses, self::others($discovery->getClassMap()));
        $php = "<?php\n\n// Written by `bin/semitexa code:seal`. Read when " . self::ENV . "=1.\nreturn " . var_export(
            ['made for' => self::context($root), ...array_intersect_key(get_object_vars($map), array_flip(self::PARTS))],
            true,
        ) . ";\n";
        $temporary = $file . '.' . getmypid();
        if (@file_put_contents($temporary, $php) !== strlen($php) || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException("The map could not be written to {$file}.");
        }

        return $map;
    }

    /**
     * The scan has loaded every class by now, so PHP has what else their files declare. Each with the path
     * discovery has of its file, not the one PHP says: where a link leads may be gone at the next start.
     *
     * @param array<class-string, string> $classMap
     *
     * @return array<class-string, string>
     */
    private static function others(array $classMap): array
    {
        $others = [];
        $found = array_flip(array_filter(array_map(realpath(...), $classMap)));
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
            $declared = new \ReflectionClass($class);
            $beside = $found[(string) $declared->getFileName()] ?? null;
            if ($beside !== null && !isset($classMap[$class]) && !$declared->isAnonymous()) {
                $others[$class] = $classMap[$beside];
            }
        }

        return $others;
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

    /** The paths, the PHP, the installed packages and the project's own code the map was read under. */
    private static function context(string $root): string
    {
        $parts = [(string) self::FORMAT, $root, \PHP_VERSION, implode(',', get_loaded_extensions())];
        foreach (['installed.php', 'autoload_classmap.php', 'autoload_psr4.php'] as $name) {
            $parts[] = (string) @hash_file('xxh128', $root . '/vendor/composer/' . $name);
        }

        return hash('xxh128', implode("\0", [...$parts, ...self::project($root)]));
    }

    /**
     * The files of src/ that Composer takes code from, those behind a link to a directory too: Composer goes
     * through one, and a walk of the tree does not. By real paths, whatever order the disk lists them in.
     *
     * @return list<string> each file with what it says, each link with where it leads
     *
     * @throws \RuntimeException when a file cannot be read, or a directory listed: Composer takes a class from it by name, and nobody knows which are there
     */
    private static function project(string $root): array
    {
        $found = $seen = [];
        $directories = [$root . '/src'];
        while (($directory = array_pop($directories)) !== null) {
            $directory = realpath($directory);
            if ($directory === false || isset($seen[$directory])) {
                continue;
            }
            $seen[$directory] = true;
            if (!is_readable($directory) || !is_executable($directory)) {
                throw new \RuntimeException("{$directory} cannot be read");
            }
            /** @var \SplFileInfo $file */
            foreach (new \FilesystemIterator($directory) as $path => $file) {
                if ($file->isDir()) {
                    $directories[] = $path;
                    if ($file->isLink()) {
                        $found[] = $path . '>' . realpath($path);
                    }
                } elseif ($file->isFile() && (in_array($file->getExtension(), self::SOURCES, true) || $file->getFilename() === 'composer.json')) {
                    $found[] = self::said($path);
                }
            }
        }
        $loadedAtOnce = $root . '/vendor/composer/autoload_files.php';
        foreach (is_file($loadedAtOnce) ? (array) include $loadedAtOnce : [] as $path) {
            // Whatever its name is.
            if (is_string($path) && isset($seen[(string) realpath(dirname($path))])) {
                $found[] = self::said($path);
            }
        }
        sort($found);

        return $found;
    }

    /** The file and what it says. Two that could not be read are not the same code. */
    private static function said(string $path): string
    {
        $hash = @hash_file('xxh128', $path);

        return $hash !== false ? "{$path}={$hash}" : throw new \RuntimeException("{$path} cannot be read");
    }
}
