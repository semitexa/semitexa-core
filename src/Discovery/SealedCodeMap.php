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
 * these installed packages and these modules of src/modules, which a host may mount into an image
 * built without them. Otherwise discovery walks the tree as
 * it always does. The file lies beside Composer's own maps, since `var` is often a volume.
 *
 * @internal
 */
final class SealedCodeMap
{
    public const string ENV = 'SEMITEXA_SEALED_CODE';

    public const string RELATIVE_FILE = 'vendor/composer/semitexa_code_map.php';

    /** Bump when the shape of the file changes. */
    private const int FORMAT = 1;

    /** @var array<string, self|null> asked once a root: null where the tree is walked */
    #[WorkerState('The map of a sealed image, keyed by project root; made when the image was built.')]
    private static array $current = [];

    /**
     * @param array<class-string, string>       $classMap   class => file, in the order discovery found them
     * @param array<class-string, list<string>> $attributes class => the attributes it carries, in the same order
     * @param array<string, list<string>>       $kinds      attribute => itself, its parents and interfaces
     * @param array<class-string, string>       $unloadable class => why it does not load
     * @param list<class-string>                $notClasses the interfaces and traits among those with attributes
     */
    public function __construct(
        public readonly array $classMap,
        public readonly array $attributes,
        public readonly array $kinds,
        public readonly array $unloadable,
        public readonly array $notClasses,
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
            BootDiagnostics::current()->skip('SealedCodeMap', self::ENV . '=1 and ' . ($stored === null ? 'there is no ' : 'other modules, PHP or packages than those of ')
                . "{$file}, so the code is walked. Run code:seal as the last step of the image's build.");

            return null;
        }
        foreach (['classMap', 'attributes', 'kinds', 'unloadable', 'notClasses'] as $part) {
            if (!is_array($stored[$part] ?? null)) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$file} has no {$part}, so the code is walked. Run code:seal again.");

                return null;
            }
        }
        /** @var array{classMap: array<class-string, string>, attributes: array<class-string, list<string>>, kinds: array<string, list<string>>, unloadable: array<class-string, string>, notClasses: list<class-string>} $stored */
        $map = new self($stored['classMap'], $stored['attributes'], $stored['kinds'], $stored['unloadable'], $stored['notClasses']);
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
        $php = "<?php\n\n// Written by `bin/semitexa code:seal`. Read when " . self::ENV . "=1.\nreturn " . var_export(
            ['made for' => self::context($root), ...get_object_vars($map)],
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

    /** The paths, the PHP, the installed packages and the project's modules the map was read under. */
    private static function context(string $root): string
    {
        $parts = [(string) self::FORMAT, $root, \PHP_VERSION, implode(',', get_loaded_extensions())];
        foreach (['installed.php', 'autoload_classmap.php', 'autoload_psr4.php'] as $name) {
            $parts[] = (string) @hash_file('xxh128', $root . '/vendor/composer/' . $name);
        }

        return hash('xxh128', implode("\0", [...$parts, ...self::modules($root . '/src/modules')]));
    }

    /** @return list<string> each file that declares code of a module, with what it says */
    private static function modules(string $directory): array
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            return [];
        }
        // A module, or the src in it, may be a link to a directory: a walk that starts inside reads it, one from above does not.
        $directories = [...(glob($directory . '/*', GLOB_ONLYDIR) ?: []), ...(glob($directory . '/*/src', GLOB_ONLYDIR) ?: [])];
        $roots = [$directory, ...array_filter($directories, static fn (string $path): bool => is_link($path) && is_readable($path))];
        $found = [];
        foreach ($roots as $root) {
            /** @var \SplFileInfo $file */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::LEAVES_ONLY, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $file) {
                if ($file->isFile() && ($file->getExtension() === 'php' || $file->getFilename() === 'composer.json')) {
                    $found[] = $file->getPathname() . '=' . @hash_file('xxh128', $file->getPathname());
                }
            }
        }
        sort($found);

        return $found;
    }
}
