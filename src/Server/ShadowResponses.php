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
        404 => 'Not Found',
        413 => 'Payload Too Large',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
        503 => 'Service Unavailable',
    ];

    /** Headers that name the framework or its internals, dropped whatever their value. */
    private const DROPPED = ['allow', 'server', 'server-timing', 'x-powered-by'];

    /** @var array<string, string> */
    private static array $pages = [];

    /**
     * @param array<string, string> $headers
     */
    public static function status(int $status, string $host, array $headers = []): HttpResponse
    {
        $status = isset(self::REASONS[$status]) ? $status : 500;

        return new HttpResponse(
            self::page($status, $host),
            $status,
            ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store'] + $headers,
        );
    }

    /**
     * A 404, 413, 429, 500 or 503 an opted-in route answered with (a refusal
     * of the pipeline, such as #[RateLimit]'s, renders the framework's body)
     * becomes the neutral or app page, keeping Retry-After. Other statuses are
     * the route's own.
     */
    public static function neutralIfFramework(HttpResponse $response, string $host): HttpResponse
    {
        $status = $response->getStatusCode();
        if ($response->isAlreadySent() || !isset(self::REASONS[$status])) {
            return $response;
        }
        $kept = [];
        foreach ($response->getHeaders() as $name => $value) {
            if (strtolower($name) === 'retry-after' && is_string($value)) {
                $kept['Retry-After'] = $value;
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
        $key = $host . '|' . $status;
        if (!isset(self::$pages[$key])) {
            self::$pages[$key] = self::appPage($status, $host)
                ?? '<!DOCTYPE html><html><head><title>' . $status . ' ' . self::REASONS[$status] . '</title></head>'
                . '<body><h1>' . self::REASONS[$status] . '</h1></body></html>';
        }

        return self::$pages[$key];
    }

    private static function appPage(int $status, string $host): ?string
    {
        $dir = rtrim((string) (Environment::getEnvValue('SHADOW_ERROR_PAGES') ?? ''), '/');
        if ($dir === '') {
            return null;
        }
        foreach ([$dir . '/' . $host . '/' . $status . '.html', $dir . '/' . $status . '.html'] as $file) {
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
