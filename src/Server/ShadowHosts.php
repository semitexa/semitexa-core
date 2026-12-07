<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Attribute\ServedOnShadowHosts;
use Semitexa\Core\Environment;
use Semitexa\Core\Support\CoroutineLocal;

/**
 * The hosts in shadow mode (SHADOW_HOSTS, a comma list) and the routes that
 * answer on them (ep-shadow-mode). `*` puts every host in shadow mode but
 * those in SHADOW_EXCEPT_HOSTS (the console's), so a request with an unknown
 * Host, or none, a scanner's on the bare IP, gets no framework answer either. A shadow host shows nothing that names
 * Semitexa, Swoole or PHP: only the routes an app opts in with
 * #[ServedOnShadowHosts] answer there, sessionless, and everything else gets a
 * plain 404 (ShadowResponses).
 */
final class ShadowHosts
{
    /** The request's shadow host, while Application::handleShadowRequest serves it. */
    private const CURRENT = 'semitexa.shadow_host';

    /** @var array<string, true> */
    private array $hosts = [];

    /** @var array<string, true> */
    private array $except = [];

    private bool $everyHost = false;

    /** @var array<string, list<string>|null> request class => its hosts ([] all), null when not opted in */
    private static array $optIns = [];

    private static ?self $fromEnvironment = null;
    private static ?string $fromEnvironmentFor = null;

    /**
     * @param list<string> $hosts
     * @param list<string> $except
     */
    public function __construct(array $hosts, array $except = [])
    {
        foreach ($hosts as $host) {
            $normalized = self::normalize($host);
            if ($normalized === '*') {
                $this->everyHost = true;
            } elseif ($normalized !== '') {
                $this->hosts[$normalized] = true;
            }
        }
        foreach ($except as $host) {
            $normalized = self::normalize($host);
            if ($normalized !== '') {
                $this->except[$normalized] = true;
            }
        }
    }

    public static function fromEnvironment(): self
    {
        $hosts = (string) (Environment::getEnvValue('SHADOW_HOSTS') ?? '');
        $except = (string) (Environment::getEnvValue('SHADOW_EXCEPT_HOSTS') ?? '');
        if (self::$fromEnvironment === null || self::$fromEnvironmentFor !== $hosts . '|' . $except) {
            self::$fromEnvironment = new self(explode(',', $hosts), explode(',', $except));
            self::$fromEnvironmentFor = $hosts . '|' . $except;
        }

        return self::$fromEnvironment;
    }

    /** Mark the running request as a shadow host's, until CoroutineLocal::endRequest(). */
    public static function enter(string $host): void
    {
        CoroutineLocal::set(self::CURRENT, $host);
    }

    /** The shadow host the running request is on, or null. */
    public static function current(): ?string
    {
        $host = CoroutineLocal::get(self::CURRENT);

        return is_string($host) ? $host : null;
    }

    /** Named in SHADOW_HOSTS itself, not only taken in by `*`. */
    public function isListed(string $host): bool
    {
        return isset($this->hosts[$host]);
    }

    public function isEmpty(): bool
    {
        return $this->hosts === [] && !$this->everyHost;
    }

    /**
     * The shadow host a Host header names ('' for none under `*`), or null
     * when the request is not on a shadow host. Under `*` a Host that is not
     * a plain name or a bracketed IPv6 literal counts as none: it reaches
     * file paths and caches (Fable, core#292).
     */
    public function match(?string $hostHeader): ?string
    {
        $host = self::normalize($hostHeader ?? '');
        if (preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*|\[[0-9a-f:.]+\])$/', $host) !== 1) {
            $host = '';
        }
        if (isset($this->hosts[$host])) {
            return $host;
        }

        return $this->everyHost && !isset($this->except[$host]) ? $host : null;
    }

    /** Whether the payload class opted in to answer on this shadow host. */
    public static function routeAnswersOn(string $requestClass, string $host): bool
    {
        if (!array_key_exists($requestClass, self::$optIns)) {
            self::$optIns[$requestClass] = self::optInOf($requestClass);
        }
        $hosts = self::$optIns[$requestClass];
        if ($hosts === null) {
            return false;
        }

        return $hosts === [] || in_array($host, $hosts, true);
    }

    /** Lowercased, without a port or a trailing dot. */
    public static function normalize(string $host): string
    {
        $host = strtolower(trim($host));
        if (str_starts_with($host, '[')) {
            $end = strpos($host, ']');

            return $end === false ? $host : substr($host, 0, $end + 1);
        }
        $colon = strpos($host, ':');
        if ($colon !== false) {
            $host = substr($host, 0, $colon);
        }

        return rtrim($host, '.');
    }

    /** @return list<string>|null */
    private static function optInOf(string $requestClass): ?array
    {
        if (!class_exists($requestClass)) {
            return null;
        }
        for ($class = new \ReflectionClass($requestClass); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getAttributes(ServedOnShadowHosts::class) as $attribute) {
                return array_map(self::normalize(...), $attribute->newInstance()->hosts);
            }
        }

        return null;
    }
}
