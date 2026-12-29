<?php

declare(strict_types=1);

namespace Semitexa\Core\Http\Client;

/**
 * The proxy that the environment names for an address. In the console libcurl
 * reads it by itself. Inside the server curl is Swoole's hook, which reads
 * nothing: where a proxy is the only way out, every call ended in "Could not
 * resolve host" (tk-http-client-ignores-the-proxy-in-the-server).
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
     * @throws \UnexpectedValueException the hook cannot use the proxy that is named; the message says no password
     */
    public static function of(string $url): ?self
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $proxy = self::variable(...[...match ($scheme) {
            'https' => ['https_proxy', 'HTTPS_PROXY'],
            'http' => ['http_proxy'],
            default => [],
        }, 'all_proxy', 'ALL_PROXY']);
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');
        if ($proxy === '' || self::goesDirectly($host, self::variable('no_proxy', 'NO_PROXY'))) {
            return null;
        }

        $parts = parse_url(str_contains($proxy, '://') ? $proxy : 'http://' . $proxy);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \UnexpectedValueException('the proxy that the environment names has no address that can be read');
        }
        // socks5h leaves the name to the proxy, and so does the hook with either.
        $type = ['http' => 'http', 'socks5' => 'socks5', 'socks5h' => 'socks5'][strtolower($parts['scheme'])] ?? null;
        if ($type === null) {
            throw new \UnexpectedValueException("the environment names a proxy to be spoken to by {$parts['scheme']}, and inside the server only http and socks5 can be");
        }

        if (($parts['user'] ?? '') !== '' && ($parts['pass'] ?? '') === '') {
            // Swoole leaves out both then, and the proxy would refuse a caller who believes the name was sent.
            throw new \UnexpectedValueException('the environment names a proxy with a user and no password, which cannot be sent to it inside the server');
        }

        return new self($type, $parts['host'], $parts['port'] ?? self::DEFAULT_PORT, rawurldecode($parts['user'] ?? ''), rawurldecode($parts['pass'] ?? ''));
    }

    /** @return array<int, string> */
    public function curlOptions(): array
    {
        // Told apart: of an address with the credentials in it the hook takes them as they stand there, encoded.
        return [CURLOPT_PROXY => "{$this->scheme}://{$this->host}:{$this->port}"]
            + ($this->user === '' ? [] : [CURLOPT_PROXYUSERNAME => $this->user, CURLOPT_PROXYPASSWORD => $this->password]);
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
        $address = @inet_pton($host);
        $host = strtolower($address === false && str_ends_with($host, '.') ? substr($host, 0, -1) : $host);
        foreach (preg_split('/[ \t]*,[ \t,]*/', trim($list, " \t")) ?: [] as $one) {
            // After a blank without a comma libcurl reads no further.
            [$one, $rest] = [strtok($one, " \t"), strpbrk($one, " \t")];
            if ($one !== false && ($address === false ? self::isUnder($host, strtolower($one)) : self::isWithin($address, $one))) {
                return true;
            }
            if ($rest !== false) {
                return false;
            }
        }

        return false;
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
