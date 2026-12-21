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

    /** @var array<class-string, string> a twin's class => its entry, so a route under it is refused, not unmanaged */
    private array $twinEntries = [];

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
     * A twin's entry path counts too: a route under it belongs to an app the catalog cannot
     * vouch for, so it is refused like the twin itself, not left unmanaged (review, Fable).
     *
     * @throws UnknownAppException when the longest entry path $path is under is a twin's
     */
    public function appAt(string $path): ?string
    {
        $entries = [];
        foreach ($this->apps() as $name => $entry) {
            $entries[] = [$entry['app']->entry, $name, null];
        }
        foreach ($this->twinEntries as $class => $entry) {
            $entries[] = [$entry, null, $class];
        }
        $found = null;
        $length = 0;
        foreach ($entries as [$entry, $name, $twin]) {
            $entryPath = rtrim((string) parse_url($entry, PHP_URL_PATH), '/');
            if ($entryPath === '' || strlen($entryPath) <= $length) {
                continue;
            }
            if ($path === $entryPath || str_starts_with($path, $entryPath . '/')) {
                $found = [$name, $twin];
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
        foreach ($this->classesWith(AsApp::class) as $class) {
            try {
                $attributes = (new ReflectionClass($class))->getAttributes(AsApp::class);
                if ($attributes !== []) {
                    $read[$class] = $attributes[0]->newInstance();
                }
            } catch (\Throwable $e) {
                $this->broken[$class] = sprintf('%s is an app that cannot be read: %s', $class, $e->getMessage());
                StaticLoggerBridge::warning('tool', 'An app cannot be read; its routes and tools are refused', ['class' => $class, 'exception' => $e::class, 'message' => $e->getMessage()]);
            }
        }

        /** @var array<string, list<class-string>> $byName */
        $byName = [];
        foreach ($read as $class => $app) {
            $byName[$app->name][] = $class;
        }
        $apps = [];
        foreach ($byName as $name => $classes) {
            if (count($classes) > 1) {
                sort($classes);
                foreach ($classes as $class) {
                    $this->twinEntries[$class] = $read[$class]->entry;
                    $this->broken[$class] = sprintf("The app name '%s' is taken by %s; one name, one app, so none of them opens.", $name, implode(' and ', $classes));
                }
                StaticLoggerBridge::error('tool', 'Two apps share one name; both are refused', ['name' => $name, 'classes' => $classes]);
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
        $target = $part[0]->newInstance()->app;
        if (!isset($this->names[$target])) {
            throw new UnknownAppException(sprintf('%s says it is part of %s, which is no app the catalog lists (#[AsApp]).', $class, $target));
        }

        return $this->names[$target];
    }
}
