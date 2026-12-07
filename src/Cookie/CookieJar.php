<?php

declare(strict_types=1);

namespace Semitexa\Core\Cookie;

use Semitexa\Core\Http\SecureCookieSetting;
use Semitexa\Core\Request;

/**
 * Cookie jar: reads from Request, collects Set-Cookie lines for Response.
 *
 * set() is safe by default (tk-cookie-jar-safe-defaults-and-unknown-options):
 * HttpOnly and SameSite=Lax unless the caller says otherwise, and Secure as
 * SESSION_COOKIE_SECURE decides for this request (SecureCookieSetting, the
 * source SessionPhase and LocalePhase use). A cookie a script reads or writes
 * passes httpOnly: false: a browser will not let a script overwrite an
 * HttpOnly cookie. An option key it does not know throws instead of being
 * dropped (httponly, samesite, max_age were silently ignored).
 *
 * It refuses what a browser would drop without a word
 * (tk-cookie-jar-refuses-cookies-browsers-drop): a name and value whose
 * encoded lengths add up to over 4096 bytes, SameSite=None without Secure, and a SameSite other than
 * lax, strict or none. remove() sends the expiring line as before.
 */
final class CookieJar implements CookieJarInterface
{
    /** The option keys set() accepts. */
    public const OPTIONS = ['expires', 'maxAge', 'path', 'domain', 'secure', 'httpOnly', 'sameSite'];

    /** What browsers keep of one cookie's name and value, encoded (RFC 6265 §6.1). */
    public const MAX_BYTES = 4096;

    /** @var array<string, string> */
    private array $requestCookies = [];

    /** @var list<string> */
    private array $setCookieLines = [];

    private readonly bool $secureByDefault;

    public function __construct(Request $request)
    {
        $this->requestCookies = $request->cookies;
        $this->secureByDefault = SecureCookieSetting::fromEnvironment()->secureFor($request->getScheme() === 'https');
    }

    public function get(string $name, ?string $default = null): ?string
    {
        $v = $this->requestCookies[$name] ?? null;
        return $v !== null && $v !== '' ? $v : $default;
    }

    public function has(string $name): bool
    {
        return isset($this->requestCookies[$name]) && $this->requestCookies[$name] !== '';
    }

    public function set(string $name, string $value, array $options = []): void
    {
        $unknown = array_diff(array_keys($options), self::OPTIONS);
        if ($unknown !== []) {
            throw new \InvalidArgumentException(sprintf(
                "Cookie '%s': unknown option %s. Accepted: %s.",
                $name,
                implode(', ', array_map(static fn (int|string $key): string => "'{$key}'", $unknown)),
                implode(', ', self::OPTIONS),
            ));
        }
        $options += ['httpOnly' => true, 'sameSite' => 'Lax', 'secure' => $this->secureByDefault];

        $sameSite = strtolower($options['sameSite']);
        if (!in_array($sameSite, ['lax', 'strict', 'none'], true)) {
            throw new \InvalidArgumentException(sprintf("Cookie '%s': SameSite '%s' is not lax, strict or none; a browser ignores it.", $name, $options['sameSite']));
        }
        if ($sameSite === 'none' && empty($options['secure'])) {
            throw new \InvalidArgumentException(sprintf("Cookie '%s': SameSite=None without Secure is dropped by browsers. Add 'secure' => true.", $name));
        }
        // Name plus value, without the '=': what Chromium counts (parsed_cookie.cc).
        $bytes = strlen(rawurlencode($name)) + strlen(rawurlencode($value));
        if ($bytes > self::MAX_BYTES) {
            throw new \InvalidArgumentException(sprintf(
                "Cookie '%s' is %d bytes encoded, over the %d browsers keep. Keep the data in the session or storage and put a key in the cookie.",
                $name,
                $bytes,
                self::MAX_BYTES,
            ));
        }

        $this->setCookieLines[] = self::line($name, $value, $options);
    }

    public function remove(string $name, string $path = '/', ?string $domain = null): void
    {
        $options = [
            'path' => $path,
            'maxAge' => 0,
            'expires' => time() - 3600,
        ];
        if ($domain !== null) {
            $options['domain'] = $domain;
        }
        $this->setCookieLines[] = self::line($name, '', $options);
    }

    public function getSetCookieLines(): array
    {
        return $this->setCookieLines;
    }

    /** @param array{expires?: int, maxAge?: int, path?: string, domain?: string, secure?: bool, httpOnly?: bool, sameSite?: string} $options */
    private static function line(string $name, string $value, array $options): string
    {
        $parts = [rawurlencode($name) . '=' . rawurlencode($value)];

        if (isset($options['expires'])) {
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s \G\M\T', $options['expires']);
        }
        if (isset($options['maxAge'])) {
            $parts[] = 'Max-Age=' . $options['maxAge'];
        }
        $parts[] = 'Path=' . ($options['path'] ?? '/');
        if (isset($options['domain'])) {
            $parts[] = 'Domain=' . $options['domain'];
        }
        if (!empty($options['secure'])) {
            $parts[] = 'Secure';
        }
        if (!empty($options['httpOnly'])) {
            $parts[] = 'HttpOnly';
        }
        if (isset($options['sameSite'])) {
            $parts[] = 'SameSite=' . $options['sameSite'];
        }

        return implode('; ', $parts);
    }
}
