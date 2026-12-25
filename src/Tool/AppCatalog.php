<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use ReflectionClass;
use Semitexa\Core\Discovery\ClassDiscovery;
use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Every #[AsApp] in the code, by name, and which app a class or a route belongs to: what a site
 * turns off or restricts goes off with every piece of the app ({@see AppAccessRule}).
 *
 * Read once per catalog: a server builds one per worker, not per request. An app that is not
 * allowed in this install is still listed; the rule refuses it.
 *
 * A mistake stays with the app it is in (review, Fable): two apps of one name, an app that cannot
 * be read, or a #[PartOfApp] naming no app is listed by {@see problems()}, and asking which app
 * such a class belongs to throws {@see UnknownAppException}, which a door maps to Refused. Two apps
 * of one name are both refused and neither is listed, so a project app named `settings` never
 * takes the rows, the grants or the ceilings of another package's. Two apps on one entry path stay
 * listed, but the path no longer says whose a route is: a route there needs a #[PartOfApp].
 * A mistake in an #[AppWindow] is listed too and takes nothing from the app: that window behaves as if
 * the attribute was not there.
 *
 * It speaks for the classes discovery returns. A class PHP cannot load is not among them, so an app
 * in one is in neither {@see apps()} nor {@see problems()}; discovery reports it at boot.
 */
final class AppCatalog
{
    /** @var array<string, array{class: class-string, app: AsApp}>|null by name */
    private ?array $apps = null;

    /** @var array<string, string> app class => name, the apps listed */
    private array $names = [];

    /** @var array<string, string> class => what is wrong with it */
    private array $broken = [];

    /** @var array<string, string|false|null> class => its app; false: said to be of no app; null: says nothing */
    private array $owners = [];

    /** @var array<string, string> entry path => the listed app that owns it */
    private array $pathOwners = [];

    /**
     * Entry path => why no route under it is given an app: a twin's, an unreadable app's, or one
     * two listed apps share. Such a route is refused, not unmanaged.
     *
     * @var array<string, string>
     */
    private array $refusedPaths = [];

    /** @var array<string, string> class of a listed app => the entry path it shares with another */
    private array $sharedEntries = [];

    /** @var array<string, array<string, AppWindow>> class => the windows it declares, by name */
    private array $windows = [];

    /** @var array<string, list<string>> class => what is wrong with each #[AppWindow] of it */
    private array $wrongWindows = [];

    /**
     * @param list<class-string>|null $classes the classes to read instead of discovering them (tests)
     */
    public function __construct(
        private ?ClassDiscovery $classDiscovery = null,
        private readonly ?array $classes = null,
    ) {
    }

    /**
     * Copies: an #[AsApp] is writable, and a caller's edit must not reach the worker's catalog.
     *
     * @return array<string, array{class: class-string, app: AsApp}> by name, sorted
     */
    public function apps(): array
    {
        return array_map(static fn (array $entry): array => ['class' => $entry['class'], 'app' => clone $entry['app']], $this->listed());
    }

    /** The app named $name, a copy; null for none, or for a name two apps took. */
    public function find(string $name): ?AsApp
    {
        $app = $this->listed()[$name]['app'] ?? null;

        return $app === null ? null : clone $app;
    }

    /**
     * How the window $name of the app $app behaves, by the #[AppWindow] of its class; '' is the main
     * window. A name nobody declared, such as one an address makes up, is the main window's too, and
     * without an attribute for that one a window asks about unsaved changes and has every button.
     */
    public function window(string $app, string $name = ''): AppWindow
    {
        $class = $this->listed()[$app]['class'] ?? null;
        $declared = $class === null ? [] : $this->windowsOf($class);

        return $declared[$name] ?? $declared[''] ?? new AppWindow();
    }

    /**
     * What is wrong in the code's apps, one line per class: a test pins it empty, app:list prints it.
     * Two apps that share an entry path are named too, unless $sharedEntries is false: that harms
     * nothing while each route there says whose it is.
     *
     * @return array<string, string> class => all that is wrong with it
     */
    public function problems(bool $sharedEntries = true): array
    {
        $this->listed();
        foreach ($this->classesWith(PartOfApp::class) as $class) {
            try {
                $this->appOf($class);
            } catch (UnknownAppException) {
                // recorded in $this->broken
            }
        }
        foreach ($this->classesWith(AppWindow::class) as $class) {
            $this->windowsOf($class);
            if ((new ReflectionClass($class))->getAttributes(AsApp::class) === []) {
                $this->wrongWindow($class, sprintf('%s has an #[AppWindow] and is no app: it belongs beside an #[AsApp].', $class));
            }
        }
        /** @var array<string, list<string>> $problems */
        $problems = [];
        foreach ([$this->broken, $this->wrongWindows, $sharedEntries ? $this->sharedEntries : []] as $found) {
            foreach ($found as $class => $why) {
                $problems[$class] = [...$problems[$class] ?? [], ...(array) $why];
            }
        }
        ksort($problems);

        return array_map(static fn (array $why): string => implode(' ', $why), $problems);
    }

    /**
     * The name of the app $class belongs to: the app it is, the one its #[PartOfApp] names (the
     * attribute wins over the path), or the one whose entry path $routePath is or starts under.
     * Null: no app's, which no site manages; #[PartOfApp(null)] says so for a route under an entry path.
     *
     * @param class-string $class
     * @throws UnknownAppException when the class is an app or part of one the catalog cannot vouch for
     */
    public function appOf(string $class, ?string $routePath = null): ?string
    {
        $this->listed();
        $class = self::asDeclared($class);
        if (!array_key_exists($class, $this->owners) && !isset($this->broken[$class])) {
            try {
                $this->owners[$class] = $this->declaredApp($class);
            } catch (UnknownAppException $e) {
                $this->broken[$class] = $e->getMessage();
            }
        }
        if (isset($this->broken[$class])) {
            throw new UnknownAppException($this->broken[$class]);
        }

        $owner = $this->owners[$class];
        if ($owner === false) {
            return null;
        }

        return $owner ?? ($routePath === null ? null : $this->appAt($routePath));
    }

    /**
     * The app whose entry path $path is, or is under; the longest such path wins.
     *
     * A refused app's entry path counts too, a twin's or an unreadable app's: a route under it
     * belongs to an app the catalog cannot vouch for, so it is refused like that app, not left
     * unmanaged (review, Fable; core#337). So is a path two listed apps share: which one's site
     * settings hold there is not the catalog's to guess.
     *
     * An app whose entry is the root, `/`, owns `/` itself and nothing under it: every route of
     * a site is under `/`, and one app owning them all would let it turn the whole site off.
     *
     * @throws UnknownAppException when the longest entry path $path is under gives no one app
     */
    public function appAt(string $path): ?string
    {
        $this->listed(); // builds the catalog, its paths included
        $found = null;
        foreach ([...array_keys($this->refusedPaths), ...array_keys($this->pathOwners)] as $key) {
            // An array key that reads as a number turns into an int: the path is the string.
            $entryPath = (string) $key;
            $under = $entryPath === ''
                ? rtrim($path, '/') === ''
                : $path === $entryPath || str_starts_with($path, $entryPath . '/');
            if ($under && ($found === null || strlen($entryPath) > strlen($found))) {
                $found = $entryPath;
            }
        }
        if ($found === null) {
            return null;
        }
        if (isset($this->refusedPaths[$found])) {
            throw new UnknownAppException($this->refusedPaths[$found]);
        }

        return $this->pathOwners[$found];
    }

    /** @return array<string, array{class: class-string, app: AsApp}> by name, sorted */
    private function listed(): array
    {
        return $this->apps ??= $this->build();
    }

    /** @return array<string, array{class: class-string, app: AsApp}> */
    private function build(): array
    {
        $read = [];
        /** @var array<string, array<class-string, class-string>> $unreadableNamed name it gives => unreadable apps */
        $unreadableNamed = [];
        foreach ($this->classesWith(AsApp::class) as $class) {
            $attributes = [];
            try {
                $attributes = (new ReflectionClass($class))->getAttributes(AsApp::class);
                if ($attributes !== []) {
                    $read[$class] = $attributes[0]->newInstance();
                }
            } catch (\Throwable $e) {
                $this->broken[$class] = sprintf('%s is an app that cannot be read: %s', $class, $e->getMessage());
                $this->report('An app cannot be read; its routes and tools are refused', ['class' => $class, 'exception' => $e::class, 'message' => $e->getMessage()]);
                // What the attributes say, unbuilt: an entry keeps its routes refused, and a name
                // keeps a readable app of that name from taking its rows (review, core#337). Every
                // one of them: a repeated #[AsApp] cannot be built, and each names an app.
                foreach ($attributes as $attribute) {
                    [$name, $entry] = self::saidBy($attribute);
                    if ($entry !== null) {
                        $this->refusedPaths[self::entryPath($entry)] ??= $this->broken[$class];
                    }
                    if ($name !== null) {
                        $unreadableNamed[$name][$class] = $class;
                    }
                }
            }
        }

        /** @var array<string, list<class-string>> $byName */
        $byName = [];
        foreach ($read as $class => $app) {
            $byName[$app->name][] = $class;
        }
        $apps = [];
        foreach ($byName as $key => $classes) {
            // An array key that reads as a number turns into an int: the name is the string.
            $name = (string) $key;
            $others = $unreadableNamed[$name] ?? [];
            if (count($classes) > 1 || $others !== []) {
                $all = [...$classes, ...array_values($others)];
                sort($all);
                foreach ($classes as $class) {
                    $this->broken[$class] = sprintf("The app name '%s' is taken by %s; one name, one app, so none of them opens.", $name, implode(' and ', $all));
                    $this->refusedPaths[self::entryPath($read[$class]->entry)] ??= $this->broken[$class];
                }
                $this->report('Two apps share one name; both are refused', ['name' => $name, 'classes' => $all]);
                continue;
            }
            $apps[$name] = ['class' => $classes[0], 'app' => $read[$classes[0]]];
            $this->names[$classes[0]] = $name;
        }
        ksort($apps);
        $this->readPaths($apps);

        return $apps;
    }

    /**
     * Whose route a path is, for the listed apps; a path two of them share is refused.
     *
     * @param array<string, array{class: class-string, app: AsApp}> $apps
     */
    private function readPaths(array $apps): void
    {
        /** @var array<string, array<string, class-string>> $byPath entry path => app name => class */
        $byPath = [];
        foreach ($apps as $name => $entry) {
            $byPath[self::entryPath($entry['app']->entry)][(string) $name] = $entry['class'];
        }
        foreach ($byPath as $path => $classes) {
            if (count($classes) === 1) {
                $this->pathOwners[$path] = (string) array_key_first($classes);
                continue;
            }
            $all = array_values($classes);
            sort($all);
            $why = sprintf("The entry path '%s' is shared by %s; a route there belongs to neither unless its class has a #[PartOfApp].", $path === '' ? '/' : $path, implode(' and ', $all));
            $this->refusedPaths[$path] ??= $why;
            foreach ($all as $class) {
                $this->sharedEntries[$class] = $why;
            }
            $this->report('Two apps share one entry path; a route there with no #[PartOfApp] is refused', ['path' => $path, 'classes' => $all]);
        }
    }

    /**
     * @param class-string $class
     * @return array<string, AppWindow> by name; one that cannot be read, or whose name is taken, is left out
     */
    private function windowsOf(string $class): array
    {
        if (isset($this->windows[$class])) {
            return $this->windows[$class];
        }
        $windows = [];
        foreach ((new ReflectionClass($class))->getAttributes(AppWindow::class) as $attribute) {
            try {
                $window = $attribute->newInstance();
            } catch (\Throwable $e) {
                $this->wrongWindow($class, sprintf('%s has an #[AppWindow] that cannot be read: %s', $class, $e->getMessage()));
                continue;
            }
            if (isset($windows[$window->name])) {
                $this->wrongWindow($class, sprintf('%s declares its %s twice; the first one holds.', $class, $window->name === '' ? 'main window' : "window '{$window->name}'"));
                continue;
            }
            $windows[$window->name] = $window;
        }

        return $this->windows[$class] = $windows;
    }

    private function wrongWindow(string $class, string $why): void
    {
        if (in_array($why, $this->wrongWindows[$class] ?? [], true)) {
            return; // problems() asks a class that is no app each time
        }
        $this->wrongWindows[$class][] = $why;
        $this->report('A window of an app is declared wrong; it behaves as if that #[AppWindow] was not there', ['class' => $class, 'message' => $why]);
    }

    /** An entry's path without its trailing slash; the root is ''. */
    private static function entryPath(string $entry): string
    {
        return rtrim((string) parse_url($entry, PHP_URL_PATH), '/');
    }

    /**
     * The name and the entry an #[AsApp] that cannot be built gives, null for what it does not.
     *
     * @param \ReflectionAttribute<AsApp> $attribute
     * @return array{?string, ?string}
     */
    private static function saidBy(\ReflectionAttribute $attribute): array
    {
        try {
            $arguments = $attribute->getArguments();
        } catch (\Throwable) {
            // One argument PHP cannot evaluate (a constant of a missing class) fails them all. The
            // caller has recorded and reported that cause; the literal ones are still read here.
            $arguments = self::literalArguments($attribute);
        }
        $name = $arguments['name'] ?? $arguments[0] ?? null;
        $entry = $arguments['entry'] ?? $arguments[2] ?? null;

        return [is_string($name) ? $name : null, is_string($entry) ? $entry : null];
    }

    /**
     * The arguments written as plain strings, read without evaluating any: PHP prints an attribute's
     * arguments as they are in the code. One built from a constant is not among them.
     *
     * @param \ReflectionAttribute<AsApp> $attribute
     * @return array<int|string, string>
     */
    private static function literalArguments(\ReflectionAttribute $attribute): array
    {
        preg_match_all("/^\s*Argument #(\d+) \[ (?:(\w+) = )?'(.*)' \]$/m", (string) $attribute, $found, PREG_SET_ORDER);
        $arguments = [];
        foreach ($found as [, $position, $name, $value]) {
            $arguments[$name === '' ? (int) $position : $name] = $value;
        }

        return $arguments;
    }

    /** @param array<string, mixed> $context */
    private function report(string $message, array $context): void
    {
        try {
            StaticLoggerBridge::error('tool', $message, $context);
        } catch (\Throwable) {
            // Hidden: that the log itself failed. The problem stays in problems(), and one app's
            // mistake must not stop the catalog for every other app.
        }
    }

    /**
     * @param class-string $attribute
     * @return list<class-string>
     */
    private function classesWith(string $attribute): array
    {
        if ($this->classes !== null) {
            return array_values(array_filter(
                $this->classes,
                static fn (string $class): bool => class_exists($class) && (new ReflectionClass($class))->getAttributes($attribute) !== [],
            ));
        }
        /** @var list<class-string> $found */
        $found = ($this->classDiscovery ??= new ClassDiscovery())->findClassesWithAttribute($attribute);

        return $found;
    }

    /**
     * @param class-string $class
     * @throws UnknownAppException
     */
    private function declaredApp(string $class): string|false|null
    {
        if (isset($this->names[$class])) {
            return $this->names[$class];
        }
        if (!class_exists($class)) {
            return null;
        }
        $ref = new ReflectionClass($class);
        if ($ref->getAttributes(AsApp::class) !== []) {
            // An app the catalog did not list: not discovered, or left out above.
            throw new UnknownAppException(sprintf('%s is an app the catalog does not list.', $class));
        }
        $part = $ref->getAttributes(PartOfApp::class);
        if ($part === []) {
            return null;
        }
        try {
            $target = $part[0]->newInstance()->app;
        } catch (\Throwable $e) {
            // A malformed #[PartOfApp] stays with its class, as an unknown app (review, core#337).
            throw new UnknownAppException(sprintf('%s has a #[PartOfApp] that cannot be read: %s', $class, $e->getMessage()));
        }
        if ($target === null) {
            return false;
        }
        $target = self::asDeclared($target);
        if (!isset($this->names[$target])) {
            throw new UnknownAppException(sprintf('%s says it is part of %s, which is no app the catalog lists (#[AsApp]).', $class, $target));
        }

        return $this->names[$target];
    }

    /**
     * $class as its declaration spells it: PHP takes a name in any letter case, the catalog's names
     * are as declared. Loads nothing: every listed app was loaded to be listed, and one that cannot
     * load must stay an unknown app, not an error (review, core#337).
     *
     * @param class-string $class
     * @return class-string
     */
    private static function asDeclared(string $class): string
    {
        return class_exists($class, false) ? (new ReflectionClass($class))->getName() : $class;
    }
}
