<?php

declare(strict_types=1);

namespace Semitexa\Core\Http\Client;

/**
 * The proxy that the environment names for an address. Inside the server curl
 * is Swoole's hook, which reads nothing: where a proxy is the only way out,
 * every call ended in "Could not resolve host" (tk-http-client-ignores-the-proxy-in-the-server).
 * libcurl in the console is told it too, so that one side alone decides.
 *
 * The rules are libcurl's (lib/proxy.c, 8.24): a name in lower case comes
 * first, an empty value is none, and HTTP_PROXY in capitals is not read, as a
 * web server may have made it of a visitor's `Proxy` header.
 *
 * @internal
 */
final readonly class EnvironmentProxy
{
    /** What libcurl assumes where the address of a proxy names no port. */
    private const DEFAULT_PORT = 1080;

    /** What Swoole has room for: a longer `user:password` goes to an HTTP proxy cut short, and a longer half of one to none: the call goes directly. */
    private const HTTP_CREDENTIALS_MAX = 255;
    private const SOCKS_CREDENTIAL_MAX = 250;

    private const UNREADABLE = 'the proxy that the environment names has no address that can be read';

    private function __construct(
        private string $scheme,
        private string $host,
        private int $port,
        private string $user,
        #[\SensitiveParameter]
        private string $password,
    ) {}

    /**
     * Null: the address is reached directly.
     *
     * @param array<string, list<string>> $headers the request's own, a `Host` among them
     * @throws \UnexpectedValueException the hook cannot use the proxy that is named; the message says no password
     */
    public static function of(string $url, #[\SensitiveParameter] array $headers = []): ?self
    {
        $url = self::address($url);
        $proxy = self::named($url);
        if ($proxy === null) {
            return null;
        }

        $parts = parse_url(str_contains($proxy, '://') ? $proxy : 'http://' . $proxy);
        // With a sign mistyped the "host" is all of it, and would be said in an error with the password in it.
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || preg_match('/^(\[[0-9a-f:.]+\]|[^\s:%@\\\\\[\]]+)$/iD', $parts['host']) !== 1) {
            throw new \UnexpectedValueException(self::UNREADABLE);
        }
        if (str_starts_with($parts['host'], '[')) {
            throw new \UnexpectedValueException('the environment names a proxy by an IPv6 address, and inside the server only a name or an IPv4 address can be reached');
        }
        // socks5h leaves the name to the proxy, and so does the hook with either.
        $type = ['http' => 'http', 'socks5' => 'socks5', 'socks5h' => 'socks5'][strtolower($parts['scheme'])] ?? null;
        if ($type === null) {
            throw new \UnexpectedValueException("the environment names a proxy to be spoken to by {$parts['scheme']}, and inside the server only http and socks5 can be");
        }

        $user = rawurldecode($parts['user'] ?? '');
        $password = rawurldecode($parts['pass'] ?? '');
        if (($user === '') !== ($password === '')) {
            // Swoole leaves out both then, and the proxy would refuse a caller who believes the one was sent.
            throw new \UnexpectedValueException('the environment names a proxy with a user and no password, or the other way round, which cannot be sent to it inside the server');
        }
        if ($type === 'http' ? strlen("{$user}:{$password}") > self::HTTP_CREDENTIALS_MAX : max(strlen($user), strlen($password)) > self::SOCKS_CREDENTIAL_MAX) {
            throw new \UnexpectedValueException('the environment names a proxy with a user or a password that is too long to be sent to it inside the server');
        }
        if (str_contains($user . $password, "\0")) {
            throw new \UnexpectedValueException('the environment names a proxy with a user or a password that has a NUL byte in it, and would be sent cut there');
        }
        if ($type === 'http' && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'http') {
            self::assertNamesTheSite($url, $headers);
        }

        return new self($type, $parts['host'], $parts['port'] ?? self::DEFAULT_PORT, $user, $password);
    }

    /** @return array<int, string> */
    public function curlOptions(): array
    {
        // Told apart: of an address with the credentials in it the hook takes them as they stand there, encoded.
        return [CURLOPT_PROXY => "{$this->scheme}://{$this->host}:{$this->port}"]
            + ($this->user === '' ? [] : [CURLOPT_PROXYUSERNAME => $this->user, CURLOPT_PROXYPASSWORD => $this->password]);
    }

    /**
     * Its address as it stands in the environment; null: the address is reached directly.
     *
     * With a `/`, `?` or `#` in the credentials that is not encoded the address ends there, and what stands before it is
     * taken for the host: a piece of the password, looked up as a name and said in the error. libcurl does the same, so in
     * the console too it is given what is named here, and nothing is left for it to find in the environment by itself.
     *
     * @throws \UnexpectedValueException such an address
     */
    public static function named(string $url): ?string
    {
        $url = self::address($url);
        $scheme = strtolower((string) strstr($url, ':', true));
        if ($scheme === 'file') {
            return null;
        }
        $proxy = self::variable(...[...match ($scheme) {
            'http' => ['http_proxy'], // HTTP_PROXY is what a web server makes of a header `Proxy`
            'ws' => ['ws_proxy', 'WS_PROXY', 'http_proxy'],
            'wss' => ['wss_proxy', 'WSS_PROXY', 'https_proxy', 'HTTPS_PROXY'],
            default => ["{$scheme}_proxy", strtoupper($scheme) . '_PROXY'],
        }, 'all_proxy', 'ALL_PROXY']);
        $host = trim(rawurldecode((string) parse_url($url, PHP_URL_HOST)), '[]');
        if ($proxy === '' || self::goesDirectly($host, self::variable('no_proxy', 'NO_PROXY'))) {
            return null;
        }
        if (preg_match('~^(?:[a-z][a-z0-9+.-]*://)?+[^/?#]*[/?#].*(?:@|%40)~is', $proxy) === 1) {
            throw new \UnexpectedValueException(self::UNREADABLE);
        }

        return $proxy;
    }

    /** As libcurl reads it: one to three slashes after the scheme, and without a scheme it is http. */
    private static function address(string $url): string
    {
        $read = (string) preg_replace('~^([a-z][a-z0-9+.-]*):/{1,3}(?!/)~i', '$1://', $url, 1, $hasScheme);

        return $hasScheme === 1 ? $read : 'http://' . $url;
    }

    private static function variable(string ...$names): string
    {
        foreach ($names as $name) {
            $value = getenv($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return '';
    }

    /** NO_PROXY: `*`, or names (each with all below it), addresses and networks (10.0.0.0/8), between commas. */
    private static function goesDirectly(string $host, string $list): bool
    {
        if ($host === '' || $list === '*') {
            return $list === '*';
        }
        $address = @inet_pton(self::ipv4($host) ?? $host);
        $host = strtolower($address === false && str_ends_with($host, '.') ? substr($host, 0, -1) : $host);
        foreach (preg_split('/[ \t]*,[ \t,]*/', trim($list, " \t")) ?: [] as $one) {
            $name = substr($one, 0, strcspn($one, " \t"));
            if ($name !== '' && ($address === false ? self::isUnder($host, strtolower($name)) : self::isWithin($address, $name))) {
                return true;
            }
            // After a blank without a comma libcurl reads no further.
            if ($name !== $one) {
                return false;
            }
        }

        return false;
    }

    /**
     * The hook tells an HTTP proxy the host of the request's last `Host` header: with another one the proxy would be asked
     * for another site than the address names, past NO_PROXY and whatever else has judged that.
     *
     * @param array<string, list<string>> $headers
     */
    private static function assertNamesTheSite(string $url, #[\SensitiveParameter] array $headers): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $port = parse_url($url, PHP_URL_PORT) ?: 80;
        $named = '';
        foreach ($headers as $name => $values) {
            foreach (strcasecmp((string) $name, 'Host') === 0 ? $values : [] as $value) {
                $one = strtolower(trim($value));
                // Written in another way, it is one that the hook does not see, nor another before it.
                $named = in_array($name, ['Host', 'host'], true) ? $one : '';
                if (!in_array($one, ['', $host, "{$host}:{$port}"], true)) {
                    throw new \UnexpectedValueException('a request with the Host header of another site cannot go through the proxy of the environment inside the server');
                }
            }
        }
        if ($port !== 80 && str_starts_with($host, '[') && $named !== "{$host}:{$port}") {
            // It adds the port to a host without a colon only.
            throw new \UnexpectedValueException("the proxy of the environment would be asked for port 80 of {$host}: inside the server such a request needs the header `Host: {$host}:{$port}`");
        }
    }

    /** An IPv4 address that is written shorter, in another base or with a dot at its end (127.1, 0x7f000001, 127.0.0.1.) is one all the same. */
    private static function ipv4(string $host): ?string
    {
        $parts = explode('.', str_ends_with($host, '.') ? substr($host, 0, -1) : $host);
        if (count($parts) > 4 || preg_grep('/^(0x[0-9a-f]+|0[0-7]*|[1-9][0-9]*)$/iD', $parts, PREG_GREP_INVERT) !== []) {
            return null;
        }
        $numbers = array_map(static fn (string $part): int => intval($part, 0), $parts);
        $last = (int) array_pop($numbers); // all the bytes that the ones before it leave
        if ($last >= 256 ** (4 - count($numbers)) || array_any($numbers, static fn (int $number): bool => $number > 255)) {
            return null;
        }
        foreach ($numbers as $at => $number) {
            $last += $number << (24 - 8 * $at);
        }

        return long2ip($last);
    }

    private static function isUnder(string $host, string $name): bool
    {
        $name = str_ends_with($name, '.') ? substr($name, 0, -1) : $name;
        $name = str_starts_with($name, '.') ? substr($name, 1) : $name;

        return $name === $host || str_ends_with($host, '.' . $name);
    }

    /** @param string $address as inet_pton() gives it */
    private static function isWithin(string $address, string $network): bool
    {
        $parts = explode('/', $network, 2);
        $bits = $parts[1] ?? null;
        $network = @inet_pton($parts[0]);
        $all = strlen($address) * 8;
        if ($network === false || strlen($network) !== strlen($address) || ($bits !== null && (!ctype_digit($bits) || (int) $bits > $all))) {
            return false;
        }
        $bits = (int) ($bits ?? $all);
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;

        return substr($address, 0, $bytes) === substr($network, 0, $bytes)
            && ($rest === 0 || ((ord($address[$bytes]) ^ ord($network[$bytes])) >> (8 - $rest)) === 0);
    }
}
