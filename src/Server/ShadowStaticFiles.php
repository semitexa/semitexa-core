<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Environment;
use Semitexa\Core\Support\ProjectRoot;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

/**
 * Prebuilt files a shadow host serves from a directory of its own:
 * `SHADOW_STATIC_ROOT/<host>/<path>`, before any route. The host's directory
 * may be a symlink to a built version: pointing it at another version (or
 * removing it) takes effect with the next request, nothing is cached.
 *
 * - Only GET and HEAD; anything else, and a path with no file, goes on to the
 *   routes the host serves (#[ServedOnShadowHosts]).
 * - `/` and `/dir/` serve `index.html`; `/dir` (a directory) is a 301 to `/dir/`.
 * - Nothing outside the host's directory is served: a `..` or a dot segment
 *   (`.git`, `.env`; `.well-known` aside) is refused, and the file's real path,
 *   symlinks resolved, must stay inside the directory's.
 * - A weak ETag from mtime and size; If-None-Match that matches is a 304.
 * - HTML gets no Cache-Control here (SHADOW_CACHE_CONTROL fills it); other
 *   files `public, max-age=3600`, or SHADOW_STATIC_CACHE_CONTROL.
 */
final class ShadowStaticFiles
{
    private const TYPES = [
        'html' => 'text/html; charset=utf-8',
        'htm' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'txt' => 'text/plain; charset=utf-8',
        'xml' => 'application/xml',
        'webmanifest' => 'application/manifest+json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'pdf' => 'application/pdf',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
        'mp3' => 'audio/mpeg',
    ];

    /** SHADOW_STATIC_ROOT, relative to the project root unless absolute; null when unset. */
    public static function root(): ?string
    {
        $root = trim((string) (Environment::getEnvValue('SHADOW_STATIC_ROOT') ?? ''));
        if ($root === '') {
            return null;
        }

        return rtrim(str_starts_with($root, '/') ? $root : ProjectRoot::get() . '/' . $root, '/');
    }

    /** Answer the request with one of the host's files; false when it has none, and it goes on. */
    public static function serve(SwooleRequest $request, SwooleResponse $response, string $host): bool
    {
        $root = self::root();
        if ($root === null) {
            return false;
        }
        $server = is_array($request->server) ? $request->server : [];
        $headers = is_array($request->header) ? $request->header : [];
        $query = is_string($server['query_string'] ?? null) && $server['query_string'] !== '' ? '?' . $server['query_string'] : '';
        $ifNoneMatch = $headers['if-none-match'] ?? null;
        try {
            $answer = self::find(
                $root,
                $host,
                strtoupper(is_string($server['request_method'] ?? null) ? $server['request_method'] : 'GET'),
                (is_string($server['request_uri'] ?? null) ? $server['request_uri'] : '/') . $query,
                is_string($ifNoneMatch) ? $ifNoneMatch : null,
            );
        } catch (\Throwable) {
            return false;
        }
        if ($answer === null) {
            return false;
        }

        $response->status($answer['status']);
        foreach ($answer['headers'] as $name => $value) {
            $response->header($name, $value);
        }
        $cacheControl = trim((string) (Environment::getEnvValue('SHADOW_CACHE_CONTROL') ?? ''));
        if (!isset($answer['headers']['Cache-Control']) && $cacheControl !== '') {
            $response->header('Cache-Control', $cacheControl);
        }
        if ($answer['file'] === null) {
            // A 301 or a 304 has no body, and Swoole would give it its
            // defaults: `Content-Type: text/html` (an empty value drops it) and
            // `Content-Length: 0`, which a file server never sends with a 304
            // and which RFC 9110 15.4.5 allows only as the 200's size.
            $response->header('Content-Type', '');
            if (isset($answer['size'])) {
                // With compression on and an Accept-Encoding, Swoole drops a
                // set length and sends 0 again; an empty encoding turns that
                // off for this bodiless answer (CodeRabbit, core#296).
                $response->header('Content-Encoding', '');
                $response->header('Content-Length', (string) $answer['size']);
            }
            $response->end();

            return true;
        }
        if (RawResponse::isHead($request)) {
            // As a file server says it: the size a GET would send.
            $response->header('Content-Length', (string) ($answer['size'] ?? 0));
            $response->end();

            return true;
        }
        if (!@$response->sendfile($answer['file'])) {
            // Gone between the lookup and the send (a publisher removing the
            // old version): not an empty 200 a CDN would keep for an hour.
            $response->status(404);
            $response->header('ETag', '');
            $response->header('X-Content-Type-Options', '');
            $response->header('Content-Type', 'text/html; charset=utf-8');
            $response->header('Cache-Control', 'no-store');
            $response->end(ShadowResponses::status(404, $host)->getContent());
        }

        return true;
    }

    /**
     * The answer for a static file of $host, or null when there is none and
     * the request goes on to the routes.
     *
     * @return array{status: int, headers: array<string, string>, file: ?string, size?: int}|null
     */
    public static function find(string $root, string $host, string $method, string $uri, ?string $ifNoneMatch = null): ?array
    {
        if (($method !== 'GET' && $method !== 'HEAD') || $host === '') {
            return null;
        }
        // PHP keeps resolved paths (realpath_cache_ttl): a symlink the
        // publisher switched or removed would serve the old version for
        // minutes. All of it is forgotten before each lookup, not only this
        // host's path: a link further down (host -> current -> v1) is kept
        // under its own (Fable, core#293). Measured: about 10 µs a lookup.
        clearstatcache(true);
        $base = realpath($root . '/' . $host);
        if ($base === false || !is_dir($base)) {
            return null;
        }

        $query = '';
        $path = $uri;
        $at = strpos($uri, '?');
        if ($at !== false) {
            $query = substr($uri, $at);
            $path = substr($uri, 0, $at);
        }
        $path = rawurldecode($path);
        if ($path === '' || $path[0] !== '/' || str_contains($path, "\0") || str_contains($path, '\\')) {
            return null;
        }
        $segments = explode('/', substr($path, 1));
        foreach ($segments as $i => $segment) {
            $last = $i === count($segments) - 1;
            if (($segment === '' && !$last) || $segment === '..' || $segment === '.'
                || ($segment !== '' && $segment[0] === '.' && !($i === 0 && $segment === '.well-known'))) {
                return null;
            }
        }

        $candidate = $base . $path;
        if (str_ends_with($path, '/')) {
            $candidate .= 'index.html';
        } elseif (is_dir($candidate)) {
            if (!is_file($candidate . '/index.html')) {
                return null;
            }

            return ['status' => 301, 'headers' => ['Location' => self::encodePath($path) . '/' . $query], 'file' => null];
        }

        $file = realpath($candidate);
        if ($file === false || !str_starts_with($file, $base . '/') || !is_file($file) || !is_readable($file)) {
            return null;
        }
        $stat = @stat($file);
        if ($stat === false) {
            return null;
        }

        // The file's real path and inode are in it: two versions with an
        // equal page of equal mtime and size are told apart, and so is a file
        // replaced by a rename (CodeRabbit, core#293). A rewrite in place of
        // equal size within the same second is not: content is not hashed on
        // every request; publish to a new version or by rename.
        $etag = 'W/"' . substr(hash('xxh128', $file . '|' . $stat['ino'] . '|' . $stat['mtime'] . '|' . $stat['size']), 0, 20) . '"';
        // The type is the requested name's: index.html -> build/page.bin is
        // HTML to the client that asked for index.html.
        $extension = strtolower(pathinfo($candidate, PATHINFO_EXTENSION));
        $headers = [
            'Content-Type' => self::TYPES[$extension] ?? 'application/octet-stream',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($extension !== 'html' && $extension !== 'htm') {
            $headers['Cache-Control'] = trim((string) (Environment::getEnvValue('SHADOW_STATIC_CACHE_CONTROL') ?? '')) ?: 'public, max-age=3600';
        }
        if ($ifNoneMatch !== null && self::matches($ifNoneMatch, $etag)) {
            unset($headers['Content-Type']);

            return ['status' => 304, 'headers' => $headers, 'file' => null, 'size' => (int) $stat['size']];
        }

        return ['status' => 200, 'headers' => $headers, 'file' => $file, 'size' => (int) $stat['size']];
    }

    private static function matches(string $ifNoneMatch, string $etag): bool
    {
        if (trim($ifNoneMatch) === '*') {
            return true;
        }
        $opaque = static fn (string $tag): string => str_starts_with($tag, 'W/') ? substr($tag, 2) : $tag;
        foreach (explode(',', $ifNoneMatch) as $tag) {
            if ($opaque(trim($tag)) === $opaque($etag)) {
                return true;
            }
        }

        return false;
    }

    private static function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }
}
