<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Environment;
use Semitexa\Core\HttpResponse;

/**
 * What a shadow host answers when its app did not: a page that names nothing,
 * or the app's own one, and a response with no header that names the
 * framework (tk-shadow-host-gate).
 *
 * An app supplies its pages as files: SHADOW_ERROR_PAGES (a directory) holding
 * <host>/<status>.html or <status>.html, the first that exists. Read once per
 * worker and status.
 */
final class ShadowResponses
{
    private const REASONS = [
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        409 => 'Conflict',
        410 => 'Gone',
        413 => 'Payload Too Large',
        415 => 'Unsupported Media Type',
        422 => 'Unprocessable Content',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    /** Headers that name the framework or its internals, dropped whatever their value. */
    private const DROPPED = ['allow', 'server', 'server-timing', 'x-powered-by'];

    /** @var array<string, string> */
    private static array $pages = [];

    /**
     * @param array<string, string|array<int|string, string>> $headers
     */
    public static function status(int $status, string $host, array $headers = []): HttpResponse
    {
        if ($status < 400 || $status > 599) {
            $status = 500;
        }

        return new HttpResponse(
            self::page($status, $host),
            $status,
            ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'] + $headers,
        );
    }

    /**
     * Any 4xx or 5xx an opted-in route answered with becomes the neutral or
     * app page, keeping Retry-After: the pipeline's own refusals (a 415, a 422
     * of the payload's validation, #[RateLimit]'s 429, an auth 401 or 403)
     * render the framework's bodies, which are its fingerprint (Fable,
     * core#292). An app that shows its own error page supplies it in
     * SHADOW_ERROR_PAGES.
     */
    public static function neutralIfFramework(HttpResponse $response, string $host): HttpResponse
    {
        $status = $response->getStatusCode();
        if ($response->isAlreadySent() || $status < 400) {
            return $response;
        }
        // Retry-After, and the app's own cookies (scrub() takes the
        // framework's out after): a refusal does not unset what the app set.
        $kept = [];
        foreach ($response->getHeaders() as $name => $value) {
            $lower = strtolower($name);
            if ($lower === 'retry-after' && is_string($value)) {
                $kept['Retry-After'] = $value;
            } elseif ($lower === 'set-cookie') {
                $kept['Set-Cookie'] = $value;
            }
        }

        return self::status($status, $host, $kept);
    }

    /**
     * The response with every framework-naming header and cookie taken out,
     * and the configured Cache-Control (SHADOW_CACHE_CONTROL) when it set none.
     */
    public static function scrub(HttpResponse $response): HttpResponse
    {
        if ($response->isAlreadySent()) {
            return $response;
        }
        $frameworkCookies = [
            strtolower((string) (Environment::getEnvValue('SESSION_COOKIE_NAME') ?? 'semitexa_session')),
            'xsrf-token',
            'locale',
        ];
        $headers = [];
        $hasCacheControl = false;
        foreach ($response->getHeaders() as $name => $value) {
            $lower = strtolower($name);
            if (in_array($lower, self::DROPPED, true) || str_starts_with($lower, 'x-semitexa-')) {
                continue;
            }
            if ($lower === 'vary') {
                $value = self::varyWithoutFramework($value);
                if ($value === '') {
                    continue;
                }
            }
            if ($lower === 'set-cookie') {
                $value = array_values(array_filter(
                    is_array($value) ? $value : [$value],
                    static fn ($line): bool => !in_array(strtolower(trim(explode('=', (string) $line, 2)[0])), $frameworkCookies, true),
                ));
                if ($value === []) {
                    continue;
                }
            }
            $hasCacheControl = $hasCacheControl || $lower === 'cache-control';
            $headers[$name] = $value;
        }
        $cacheControl = (string) (Environment::getEnvValue('SHADOW_CACHE_CONTROL') ?? '');
        if (!$hasCacheControl && $cacheControl !== '') {
            $headers['Cache-Control'] = $cacheControl;
        }

        return new HttpResponse($response->getContent(), $response->getStatusCode(), $headers);
    }

    /** The Server header a shadow host sends: SHADOW_SERVER_HEADER, or none. */
    public static function serverHeader(): string
    {
        return trim((string) (Environment::getEnvValue('SHADOW_SERVER_HEADER') ?? ''));
    }

    /** @param string|array<int|string, string> $value */
    private static function varyWithoutFramework(string|array $value): string
    {
        $tokens = [];
        foreach (is_array($value) ? $value : [$value] as $line) {
            foreach (explode(',', (string) $line) as $token) {
                $token = trim($token);
                if ($token !== '' && !str_starts_with(strtolower($token), 'x-semitexa-')) {
                    $tokens[] = $token;
                }
            }
        }

        return implode(', ', array_unique($tokens));
    }

    private static function page(int $status, string $host): string
    {
        // Kept per host only for a host SHADOW_HOSTS names: under `*` the
        // Host is the client's to choose, and a cache keyed by it grew without
        // end. Such a host's own page is read each time instead (a stat).
        if (!ShadowHosts::fromEnvironment()->isListed($host)) {
            if ($host !== '' && ($own = self::appPage($status, $host, hostOnly: true)) !== null) {
                return $own;
            }
            $host = '';
        }
        $key = $host . '|' . $status;
        if (!isset(self::$pages[$key])) {
            $reason = self::REASONS[$status] ?? ($status < 500 ? 'Bad Request' : 'Internal Server Error');
            self::$pages[$key] = self::appPage($status, $host)
                ?? '<!DOCTYPE html><html lang="en"><head><title>' . $status . ' ' . $reason . '</title></head>'
                . '<body><h1>' . $reason . '</h1></body></html>';
        }

        return self::$pages[$key];
    }

    private static function appPage(int $status, string $host, bool $hostOnly = false): ?string
    {
        $dir = rtrim(trim((string) (Environment::getEnvValue('SHADOW_ERROR_PAGES') ?? '')), '/');
        if ($dir === '') {
            return null;
        }
        if (!str_starts_with($dir, '/')) {
            $dir = \Semitexa\Core\Support\ProjectRoot::get() . '/' . $dir;
        }
        $files = $host === '' ? [] : [$dir . '/' . $host . '/' . $status . '.html'];
        if (!$hostOnly) {
            $files[] = $dir . '/' . $status . '.html';
        }
        foreach ($files as $file) {
            if (is_file($file)) {
                $page = @file_get_contents($file);
                if (is_string($page)) {
                    return $page;
                }
            }
        }

        return null;
    }
}
