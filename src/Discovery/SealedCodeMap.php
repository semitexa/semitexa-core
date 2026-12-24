<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Support\ProjectRoot;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Process;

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
 * these installed packages. Otherwise discovery walks the tree as it always does.
 *
 * The project's own code, src/, a host may mount into an image built without it. There a second map
 * answers for the packages alone, and a walk reads src/ ({@see self::$walk}). It was made where no
 * class was loaded yet, and it has every name the packages asked for while they loaded. A src/ that
 * declares none of these changes nothing that is true of a package; with any other, all is walked.
 *
 * The files lie beside Composer's own maps, since `var` is often a volume.
 *
 * @internal
 */
final class SealedCodeMap
{
    public const string ENV = 'SEMITEXA_SEALED_CODE';

    public const string RELATIVE_FILE = 'vendor/composer/semitexa_code_map.php';

    public const string PACKAGES_FILE = 'vendor/composer/semitexa_package_map.php';

    /** Bump when the shape of the file changes. */
    private const int FORMAT = 2;

    private const array PARTS = ['classMap', 'attributes', 'kinds', 'unloadable', 'notClasses', 'others'];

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
     * @param list<string>                      $walk       directories the map says nothing of, and a walk reads
     * @param bool                              $inside     false where a walk reads all but these directories
     */
    public function __construct(
        public readonly array $classMap,
        public readonly array $attributes,
        public readonly array $kinds,
        public readonly array $unloadable,
        public readonly array $notClasses,
        public readonly array $others,
        public readonly array $walk = [],
        private readonly bool $inside = true,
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
        $own = self::projectDirectories($root);
        $file = $root . '/' . self::RELATIVE_FILE;
        $stored = self::stored($root, $file, self::PARTS, 'Run code:seal as the last step of the image\'s build.');
        $walk = [];
        if ($stored !== null && ($stored['src'] ?? null) !== self::contentOf($own)) {
            $walk = $own;
            $file = $root . '/' . self::PACKAGES_FILE;
            $stored = self::stored($root, $file, [...self::PARTS, 'asks'], 'src/ is not what the image was built with; code:seal says why there is no map of the packages alone.');
            $why = $stored === null ? null : self::declaring($own, array_change_key_case($stored['classMap'] + $stored['others']) + array_fill_keys($stored['asks'] ?? [], true));
            if ($why !== null) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$why}, so the code is walked.");

                return null;
            }
        }
        if ($stored === null) {
            return null;
        }
        $map = new self($stored['classMap'], $stored['attributes'], $stored['kinds'], $stored['unloadable'], $stored['notClasses'], $stored['others'], $walk);
        foreach (array_keys($map->unloadable) as $class) {
            // What was missing at the build may be here now, and the map does not know what the class carries.
            if (self::loads($class, $map->classMap[$class] ?? '')) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$class} did not load when {$file} was made and does now, so the code is walked. Run code:seal where it loads.");

                return null;
            }
        }

        return $map;
    }

    /**
     * What one of the two files holds.
     *
     * @param list<string> $parts
     *
     * @return array{classMap: array<class-string, string>, attributes: array<class-string, list<string>>, kinds: array<string, list<string>>, unloadable: array<class-string, string>, notClasses: list<class-string>, others: array<class-string, string>, src?: string, asks?: list<string>}|null null where it cannot be used, which is said
     */
    private static function stored(string $root, string $file, array $parts, string $hint): ?array
    {
        try {
            $stored = is_file($file) ? (static fn (string $path): mixed => include $path)($file) : null;
        } catch (\Throwable $damaged) {
            BootDiagnostics::current()->skip('SealedCodeMap', "{$file} cannot be read, so the code is walked: " . $damaged->getMessage(), $damaged);

            return null;
        }
        if (!is_array($stored) || ($stored['made for'] ?? null) !== self::context($root)) {
            BootDiagnostics::current()->skip('SealedCodeMap', self::ENV . '=1 and ' . ($stored === null ? 'there is no ' : 'other PHP or packages than those of ')
                . "{$file}, so the code is walked. {$hint}");

            return null;
        }
        foreach ($parts as $part) {
            if (!is_array($stored[$part] ?? null)) {
                BootDiagnostics::current()->skip('SealedCodeMap', "{$file} has no {$part}, so the code is walked. Run code:seal again.");

                return null;
            }
        }

        /** @var array{classMap: array<class-string, string>, attributes: array<class-string, list<string>>, kinds: array<string, list<string>>, unloadable: array<class-string, string>, notClasses: list<class-string>, others: array<class-string, string>, src?: string, asks?: list<string>} $stored */
        return $stored;
    }

    /**
     * Which file of the project declares one of these classes, or may. It reads the text, in a quarter of the
     * time the tokens take, so a name in a comment counts as well: that costs a walk, and no answer is wrong.
     *
     * @param list<string>         $directories
     * @param array<string, mixed> $names in lower case
     */
    private static function declaring(array $directories, array $names): ?string
    {
        $gap = '(?:\s|/\*.*?\*/|(?://|\#)[^\n]*\n)';
        $name = '[a-z_\x80-\xff][a-z0-9_\x80-\xff]*';
        foreach (self::sources($directories) as $path => $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) @file_get_contents($path);
            if (stripos($source, 'class_alias') !== false
                || preg_match_all("~\\bnamespace{$gap}*({$name}(?:\\\\{$name})*)?{$gap}*[;{]~is", $source, $namespaces) === false
                || preg_match_all("~\\b(?:class|interface|trait|enum){$gap}+({$name})~is", $source, $declared) === false
            ) {
                return "{$path} may declare any class (class_alias)";
            }
            foreach ($namespaces[1] === [] ? [''] : array_unique($namespaces[1]) as $namespace) {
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
        foreach ([self::RELATIVE_FILE, self::PACKAGES_FILE] as $name) {
            if (is_file($root . '/' . $name) && !@unlink($root . '/' . $name)) {
                throw new \RuntimeException("The old map {$root}/{$name} could not be removed.");
            }
        }
        ClassDiscovery::resetSharedCache();
        $map = self::read();
        $map->write($root, self::RELATIVE_FILE, ['src' => self::contentOf(self::projectDirectories($root))]);

        return $map;
    }

    /**
     * Writes the map of the packages alone, after {@see self::seal()}. In a process of its own: in this one
     * most classes are loaded, and what they asked for on the way is no longer to be heard.
     *
     * @return string|null why there is none; a start with other code in src/ then walks everything
     */
    public static function sealPackages(string $root): ?string
    {
        try {
            $process = new Process([
                \PHP_BINARY, '-d', 'memory_limit=' . ini_get('memory_limit'), '-r',
                'define("SEMITEXA_PROJECT_ROOT", $argv[1]); require $argv[1] . "/vendor/autoload.php"; echo ' . self::class . '::readPackages($argv[1]);',
                '--', $root,
            ], $root, timeout: null);
            $process->run();
        } catch (ExceptionInterface $failure) {
            return $failure->getMessage();
        }

        return is_file($root . '/' . self::PACKAGES_FILE) ? null : (trim($process->getOutput() . $process->getErrorOutput()) ?: "PHP ended with {$process->getExitCode()}.");
    }

    /**
     * What {@see self::sealPackages()} runs: a walk of all but src/, in which a package can still load from src/.
     *
     * @return string why nothing was written, if so
     */
    public static function readPackages(string $root): string
    {
        $asked = [];
        spl_autoload_register(static function (string $class) use (&$asked): void { $asked[strtolower($class)] = true; }, prepend: true);
        $before = get_included_files();
        $own = self::projectDirectories($root);
        self::$current[ProjectRoot::get()] = new self([], [], [], [], [], [], $own, inside: false);
        $map = self::read();
        $own = [...$own, ...array_filter(array_map(realpath(...), $own))];
        foreach (array_diff(get_included_files(), $before) as $file) {
            if (self::isIn($own, $file)) {
                return "the packages load {$file}.";
            }
        }
        $map->write($root, self::PACKAGES_FILE, ['asks' => array_map(strval(...), array_keys(array_diff_key($asked, array_change_key_case($map->classMap + $map->others))))]);

        return '';
    }

    private static function read(): self
    {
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

        $others = [];
        $files = array_flip(array_filter(array_map(realpath(...), $discovery->getClassMap())));
        foreach ([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()] as $class) {
            $declared = new \ReflectionClass($class);
            if (isset($files[$declared->getFileName()]) && !isset($discovery->getClassMap()[$class]) && !$declared->isAnonymous()) {
                $others[$class] = (string) $declared->getFileName();
            }
        }

        return new self($discovery->getClassMap(), $attributes, $kinds, $unloadable, $notClasses, $others);
    }

    /** @param array<string, mixed> $more */
    private function write(string $root, string $name, array $more): void
    {
        $file = $root . '/' . $name;
        $php = "<?php\n\n// Written by `bin/semitexa code:seal`. Read when " . self::ENV . "=1.\nreturn " . var_export(
            ['made for' => self::context($root), ...$more, ...array_intersect_key(get_object_vars($this), array_flip(self::PARTS))],
            true,
        ) . ";\n";
        $temporary = $file . '.' . getmypid();
        if (@file_put_contents($temporary, $php) !== strlen($php) || !@rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException("The map could not be written to {$file}.");
        }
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
        return $this->isWalked($directory . '/')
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
            fn (string $file, string $class): bool => ($this->classMap[$class] ?? null) === $file || ($this->isWalked($file) && is_file($file)),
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

    private function isWalked(string $path): bool
    {
        return $this->walk !== [] && self::isIn($this->walk, $path) === $this->inside;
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
        foreach (self::sources($directories) as $path => $file) {
            if ($file->getExtension() === 'php' || $file->getFilename() === 'composer.json') {
                $found[] = $path . '=' . @hash_file('xxh128', $path);
            }
        }
        sort($found);

        return hash('xxh128', implode("\0", $found));
    }

    /**
     * @param list<string> $directories
     *
     * @return \Generator<string, \SplFileInfo> each file once, though one directory may be in another
     */
    private static function sources(array $directories): \Generator
    {
        $seen = [];
        foreach ($directories as $directory) {
            foreach (is_dir($directory) && is_readable($directory) ? ComposerMaps::files($directory) : [] as $path => $file) {
                if (!isset($seen[$path])) {
                    $seen[$path] = true;
                    yield $path => $file;
                }
            }
        }
    }
}
