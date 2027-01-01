<?php

declare(strict_types=1);

namespace Semitexa\Core\Http;

/**
 * Decides whether a handler's redirect target may leave the response as-is,
 * or must fall back to `/` (VULN-006, open redirects).
 *
 * A target is kept when a BROWSER resolves it on this site: a same-origin
 * reference, this host or a sibling host of the same site, localhost, or one
 * of the OAuth providers a login flow hands off to. The browser is the judge,
 * not parse_url(): the two disagree on backslashes and ASCII controls, and
 * every disagreement is a way to another host.
 */
final class RedirectTarget
{
    /** Hosts a login flow legitimately hands off to. */
    private const ALLOWED_EXTERNAL_HOSTS = [
        'accounts.google.com',
        'login.microsoftonline.com',
        'github.com',
        'login.live.com',
        'appleid.apple.com',
    ];

    /**
     * $target when it is a path on this origin, $fallback otherwise.
     *
     * For a return address the browser sends back — a hidden field, a `?next=`
     * parameter — which anyone can post with a value of their own. sanitize()
     * is the wrong guard for it: a handler's own redirect may legitimately go
     * to a sibling host, localhost or a login provider, so it lets those
     * through, and `https://github.com/attacker` passes it. A return address is
     * always a path here, so nothing that leaves the origin is accepted: no
     * scheme, no host, no `//`, and none of the bytes a browser rewrites
     * (`\` read as `/`, ASCII controls and spaces dropped) that turn
     * `/\evil.com` or `/<TAB>/evil.com` into `//evil.com`.
     */
    public static function localPath(string $target, string $fallback = '/'): string
    {
        if ($target === '' || $target[0] !== '/' || str_starts_with($target, '//')
            || preg_match('/[\x00-\x20\x7F\\\\]/', $target) === 1) {
            return $fallback;
        }

        return $target;
    }

    public static function sanitize(string $url, string $requestHost): string
    {
        // Before any parsing: a browser drops ASCII controls and reads `\`
        // as `/` (WHATWG), while parse_url() does neither. So
        // `https://evil.example\@site.test/` has host site.test for PHP and
        // evil.example for the browser, and a tab can join two slashes into
        // `//host`. A target carrying either is not trusted anywhere.
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $url) === 1 || trim($url) !== $url) {
            return '/';
        }

        $parsed = parse_url($url);
        if ($parsed === false) {
            // Unparseable — reject.
            return '/';
        }

        if (!isset($parsed['host'])) {
            // Relative — allowed, but only when a browser reads it as one too.
            return self::isSameOriginReference($url, $parsed) ? $url : '/';
        }

        // Absolute: http(s) only, and a host of this site or an allowed one.
        if (isset($parsed['scheme']) && !in_array($parsed['scheme'], ['http', 'https'], true)) {
            return '/';
        }
        $redirectHost = strtolower($parsed['host']);
        $requestHost = strtolower($requestHost);
        if ($redirectHost === $requestHost
            || $redirectHost === 'localhost'
            || $redirectHost === '127.0.0.1'
            || self::isSiblingHost($redirectHost, $requestHost)
            || in_array($redirectHost, self::ALLOWED_EXTERNAL_HOSTS, true)) {
            return $url;
        }

        return '/';
    }

    /**
     * $url when it is another site's address as a browser and PHP both read it: absolute, https
     * (http only to a development host: this machine, or a name under .test, which no public name
     * server knows), no credentials, no control character,
     * space or backslash. Which site it is, is for the caller to know: see
     * ResourceResponse::setExternalRedirect().
     *
     * @throws \InvalidArgumentException
     */
    public static function external(string $url): string
    {
        $parsed = preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1 ? false : parse_url($url);
        $host = is_array($parsed) ? strtolower($parsed['host'] ?? '') : '';
        $scheme = is_array($parsed) ? strtolower($parsed['scheme'] ?? '') : '';
        // With its slashes: `https:/host` has no host for PHP, and one for a browser.
        if ($host === '' || isset($parsed['user']) || isset($parsed['pass'])
            || preg_match('~^https?://[^/?#]~i', $url) !== 1
            || ($scheme !== 'https' && !self::isForDevelopment($host))
            || !self::isHostName($host)) {
            throw new \InvalidArgumentException('A redirect to another site needs an absolute https address without credentials, such as https://provider.example/authorize.');
        }

        return $url;
    }

    /**
     * Names as DNS has them (another alphabet in punycode), IPv4, and IPv6 in its brackets: a browser goes nowhere
     * with the rest. IPv4 as four decimal numbers only: of a host that ends in a number a browser makes an address
     * whatever its spelling, and goes to this machine for 2130706433 and for 0x7f.1.
     */
    private static function isHostName(string $host): bool
    {
        if (preg_match('/(^|\.)([0-9]+|0x[0-9a-f]*)\.?$/D', $host) === 1) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        }

        return str_starts_with($host, '[')
            ? filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && str_ends_with($host, ']')
            : preg_match('/^[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?(\.[a-z0-9_]([a-z0-9_-]*[a-z0-9_])?)*\.?$/D', $host) === 1;
    }

    private static function isForDevelopment(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');
    }

    /**
     * Does a browser resolve this host-less target on the current origin?
     *
     * parse_url() finding no host is not the browser finding none. Browsers
     * (WHATWG URL) read `\` as `/` in http(s) URLs and drop TAB/CR/LF anywhere,
     * so `/\evil.com`, `\\evil.com` and `/<TAB>/evil.com` all become
     * `//evil.com`; leading spaces are trimmed the same way. A scheme with no
     * authority is no safer: `https:/evil.com` from an http page skips the
     * missing slashes and lands on evil.com, and `javascript:` has no host at all.
     *
     * @param array<string, int|string> $parsed
     */
    private static function isSameOriginReference(string $url, array $parsed): bool
    {
        if (isset($parsed['scheme'])) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $url) === 1) {
            return false;
        }

        return !str_starts_with($url, ' ') && !str_starts_with($url, '//');
    }

    /**
     * Is this redirect target another host of the SAME site?
     *
     * An application can be split across hosts on purpose — a public site on
     * the apex and a cabinet on `account.`, say — and moving a visitor between
     * them is ordinary navigation, not an open redirect. The guard above had no
     * way to say that: its allow-list is a fixed set of OAuth providers, so an
     * application redirecting to its own sibling host had the target silently
     * replaced with '/', which looks like the redirect simply not working.
     *
     * The dot is the whole point. Matching on a bare suffix is the classic
     * version of this bug: `evil-example.com` ends with `example.com`, and an
     * attacker who can register that name gets exactly the open redirect this
     * check exists to prevent. Only a real label boundary counts, in either
     * direction — parent to child, child to parent.
     */
    private static function isSiblingHost(string $redirectHost, string $requestHost): bool
    {
        if ($redirectHost === '' || $requestHost === '') {
            return false;
        }

        // A single label ("localhost", "app") has no site to be a sibling of.
        if (!str_contains($redirectHost, '.') || !str_contains($requestHost, '.')) {
            return false;
        }

        return str_ends_with($requestHost, '.' . $redirectHost)
            || str_ends_with($redirectHost, '.' . $requestHost);
    }
}
