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
 */
final class AppCatalog
{
    /** @var array<string, array{class: class-string, app: AsApp}>|null by name */
    private ?array $apps = null;

    /** @var array<class-string, ?string> */
    private array $owners = [];

    public function __construct(
        private ?ClassDiscovery $classDiscovery = null,
    ) {
    }

    /** @return array<string, array{class: class-string, app: AsApp}> by name, sorted */
    public function apps(): array
    {
        if ($this->apps !== null) {
            return $this->apps;
        }
        /** @var list<class-string> $classes */
        $classes = ($this->classDiscovery ??= new ClassDiscovery())->findClassesWithAttribute(AsApp::class);

        return $this->apps = self::fromClasses($classes);
    }

    /** The app named $name; null for none. */
    public function find(string $name): ?AsApp
    {
        return $this->apps()[$name]['app'] ?? null;
    }

    /**
     * The name of the app $class belongs to: the app it is, the one its #[PartOfApp] names, or the
     * one whose entry path $routePath is or starts under. Null: no app's, which no site manages.
     *
     * @param class-string $class
     * @throws \ValueError when its #[PartOfApp] names a class that is no app
     */
    public function appOf(string $class, ?string $routePath = null): ?string
    {
        if (!array_key_exists($class, $this->owners)) {
            $this->owners[$class] = $this->declaredApp($class);
        }

        return $this->owners[$class] ?? ($routePath === null ? null : $this->appAt($routePath));
    }

    /** The app whose entry path $path is, or is under; the longest such path wins. */
    public function appAt(string $path): ?string
    {
        $found = null;
        $length = 0;
        foreach ($this->apps() as $name => $entry) {
            $entryPath = rtrim((string) parse_url($entry['app']->entry, PHP_URL_PATH), '/');
            if ($entryPath === '' || strlen($entryPath) <= $length) {
                continue;
            }
            if ($path === $entryPath || str_starts_with($path, $entryPath . '/')) {
                $found = $name;
                $length = strlen($entryPath);
            }
        }

        return $found;
    }

    /**
     * @param list<class-string> $classes
     * @return array<string, array{class: class-string, app: AsApp}>
     */
    public static function fromClasses(array $classes): array
    {
        // In class order, so which of two apps with one name is kept does not depend on discovery.
        sort($classes);
        $apps = [];
        foreach ($classes as $class) {
            try {
                $attributes = (new ReflectionClass($class))->getAttributes(AsApp::class);
                if ($attributes === []) {
                    continue;
                }
                $app = $attributes[0]->newInstance();
                if (isset($apps[$app->name])) {
                    throw new \ValueError(sprintf("The app name '%s' is taken by %s; one name, one app.", $app->name, $apps[$app->name]['class']));
                }
                $apps[$app->name] = ['class' => $class, 'app' => $app];
            } catch (\Throwable $e) {
                StaticLoggerBridge::warning('tool', 'An app was left out of the catalog: it could not be read', [
                    'class' => $class,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }
        ksort($apps);

        return $apps;
    }

    /** @param class-string $class */
    private function declaredApp(string $class): ?string
    {
        if (!class_exists($class)) {
            return null;
        }
        $ref = new ReflectionClass($class);
        $self = $ref->getAttributes(AsApp::class);
        if ($self !== []) {
            return $self[0]->newInstance()->name;
        }
        $part = $ref->getAttributes(PartOfApp::class);
        if ($part === []) {
            return null;
        }
        $target = $part[0]->newInstance()->app;
        $app = class_exists($target) ? (new ReflectionClass($target))->getAttributes(AsApp::class) : [];
        if ($app === []) {
            throw new \ValueError(sprintf('%s says it is part of %s, which is no app (#[AsApp]).', $class, $target));
        }

        return $app[0]->newInstance()->name;
    }
}
