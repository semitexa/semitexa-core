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
 * takes the rows, the grants or the ceilings of another package's.
 */
final class AppCatalog
{
    /** @var array<string, array{class: class-string, app: AsApp}>|null by name */
    private ?array $apps = null;

    /** @var array<string, string> app class => name, the apps listed */
    private array $names = [];

    /** @var array<string, string> class => what is wrong with it */
    private array $broken = [];

    /** @var array<string, ?string> */
    private array $owners = [];

    /**
     * A refused app's class => its entry (a twin, or an app whose attribute could not be built
     * but names an entry), so a route under it is refused, not unmanaged.
     *
     * @var array<class-string, string>
     */
    private array $brokenEntries = [];

    /**
     * @param list<class-string>|null $classes the classes to read instead of discovering them (tests)
     */
    public function __construct(
        private ?ClassDiscovery $classDiscovery = null,
        private readonly ?array $classes = null,
    ) {
    }

    /** @return array<string, array{class: class-string, app: AsApp}> by name, sorted */
    public function apps(): array
    {
        return $this->apps ??= $this->build();
    }

    /** The app named $name; null for none, or for a name two apps took. */
    public function find(string $name): ?AsApp
    {
        return $this->apps()[$name]['app'] ?? null;
    }

    /**
     * What is wrong in the code's apps, one line per class: a test pins it empty, a doctor prints it.
     *
     * @return array<string, string> class => problem
     */
    public function problems(): array
    {
        $this->apps();
        foreach ($this->classesWith(PartOfApp::class) as $class) {
            try {
                $this->appOf($class);
            } catch (UnknownAppException) {
                // recorded in $this->broken
            }
        }
        ksort($this->broken);

        return $this->broken;
    }

    /**
     * The name of the app $class belongs to: the app it is, the one its #[PartOfApp] names (the
     * attribute wins over the path), or the one whose entry path $routePath is or starts under.
     * Null: no app's, which no site manages.
     *
     * @param class-string $class
     * @throws UnknownAppException when the class is an app or part of one the catalog cannot vouch for
     */
    public function appOf(string $class, ?string $routePath = null): ?string
    {
        $this->apps();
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

        return $this->owners[$class] ?? ($routePath === null ? null : $this->appAt($routePath));
    }

    /**
     * The app whose entry path $path is, or is under; the longest such path wins.
     *
     * A refused app's entry path counts too, a twin's or an unreadable app's: a route under it
     * belongs to an app the catalog cannot vouch for, so it is refused like that app, not left
     * unmanaged (review, Fable; core#337). On paths of one length the refused entry wins.
     *
     * An app whose entry is the root, `/`, owns `/` itself and nothing under it: every route of
     * a site is under `/`, and one app owning them all would let it turn the whole site off.
     *
     * @throws UnknownAppException when the longest entry path $path is under is a refused app's
     */
    public function appAt(string $path): ?string
    {
        $listed = $this->apps(); // builds the catalog, refused entries included
        // Refused entries first: a listed one of the same length then does not displace them.
        $entries = [];
        foreach ($this->brokenEntries as $class => $entry) {
            $entries[] = [$entry, null, $class];
        }
        foreach ($listed as $name => $entry) {
            $entries[] = [$entry['app']->entry, (string) $name, null];
        }
        $found = null;
        $length = -1;
        foreach ($entries as [$entry, $name, $refused]) {
            $entryPath = rtrim((string) parse_url($entry, PHP_URL_PATH), '/');
            if (strlen($entryPath) <= $length) {
                continue;
            }
            $under = $entryPath === ''
                ? rtrim($path, '/') === ''
                : $path === $entryPath || str_starts_with($path, $entryPath . '/');
            if ($under) {
                $found = [$name, $refused];
                $length = strlen($entryPath);
            }
        }
        if ($found !== null && $found[1] !== null) {
            throw new UnknownAppException($this->broken[$found[1]]);
        }

        return $found[0] ?? null;
    }

    /** @return array<string, array{class: class-string, app: AsApp}> */
    private function build(): array
    {
        $read = [];
        /** @var array<string, list<class-string>> $unreadableNamed name it gives => unreadable apps */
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
                StaticLoggerBridge::warning('tool', 'An app cannot be read; its routes and tools are refused', ['class' => $class, 'exception' => $e::class, 'message' => $e->getMessage()]);
                // What the attribute says, unbuilt: its entry keeps its routes refused, and its
                // name keeps a readable app of that name from taking its rows (review, core#337).
                $arguments = $attributes !== [] ? $attributes[0]->getArguments() : [];
                $entry = $arguments['entry'] ?? $arguments[2] ?? null;
                if (is_string($entry)) {
                    $this->brokenEntries[$class] = $entry;
                }
                $name = $arguments['name'] ?? $arguments[0] ?? null;
                if (is_string($name)) {
                    $unreadableNamed[$name][] = $class;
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
                $all = [...$classes, ...$others];
                sort($all);
                foreach ($classes as $class) {
                    $this->brokenEntries[$class] = $read[$class]->entry;
                    $this->broken[$class] = sprintf("The app name '%s' is taken by %s; one name, one app, so none of them opens.", $name, implode(' and ', $all));
                }
                StaticLoggerBridge::error('tool', 'Two apps share one name; both are refused', ['name' => $name, 'classes' => $all]);
                continue;
            }
            $apps[$name] = ['class' => $classes[0], 'app' => $read[$classes[0]]];
            $this->names[$classes[0]] = $name;
        }
        ksort($apps);

        return $apps;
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
    private function declaredApp(string $class): ?string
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
        if (!isset($this->names[$target])) {
            throw new UnknownAppException(sprintf('%s says it is part of %s, which is no app the catalog lists (#[AsApp]).', $class, $target));
        }

        return $this->names[$target];
    }
}
