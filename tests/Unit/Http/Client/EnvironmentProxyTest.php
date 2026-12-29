<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http\Client;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\EnvironmentProxy;

/**
 * The environment read as libcurl 8.24 reads it. The rows were compared with libcurl itself, and so were 4500 random ones,
 * on 2026-12-29; {@see \Semitexa\Core\Tests\Integration\Http\CurlHttpClientProxyTest} compares a few on every run.
 */
final class EnvironmentProxyTest extends TestCase
{
    private const NAMES = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'];

    /** @var array<string, string|false> the process's own */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->before[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    /** @param array<string, string> $env */
    #[Test]
    #[DataProvider('variables')]
    public function the_variable_of_the_scheme_comes_first(string $url, array $env, ?string $proxy): void
    {
        self::assertSame($proxy, self::proxyOf($url, $env)[CURLOPT_PROXY] ?? null);
    }

    /** @return iterable<string, array{string, array<string, string>, ?string}> */
    public static function variables(): iterable
    {
        yield 'nothing is set' => ['https://example.test/', [], null];
        yield 'https' => ['https://example.test/', ['HTTPS_PROXY' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'the scheme in capitals' => ['HTTPS://example.test/', ['HTTPS_PROXY' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'lower case comes first' => ['https://example.test/', ['HTTPS_PROXY' => 'http://upper:1', 'https_proxy' => 'http://lower:1'], 'http://lower:1'];
        yield 'an empty one is none' => ['https://example.test/', ['https_proxy' => '', 'HTTPS_PROXY' => 'http://upper:1'], 'http://upper:1'];
        yield 'http is another variable' => ['http://example.test/', ['HTTPS_PROXY' => 'http://proxy:3128'], null];
        yield 'http in lower case' => ['http://example.test/', ['http_proxy' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'http in capitals may be a visitor\'s header' => ['http://example.test/', ['HTTP_PROXY' => 'http://proxy:3128'], null];
        yield 'one for all' => ['https://example.test/', ['ALL_PROXY' => 'http://all:1'], 'http://all:1'];
        yield 'one for all, in lower case' => ['http://example.test/', ['ALL_PROXY' => 'http://upper:1', 'all_proxy' => 'http://all:1'], 'http://all:1'];
        yield 'its own before the one for all' => ['https://example.test/', ['all_proxy' => 'http://all:1', 'HTTPS_PROXY' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'no scheme and no port' => ['https://example.test/', ['HTTPS_PROXY' => 'proxy'], 'http://proxy:1080'];
        yield 'no scheme' => ['https://example.test/', ['HTTPS_PROXY' => 'proxy:3128'], 'http://proxy:3128'];
        yield 'socks' => ['https://example.test/', ['HTTPS_PROXY' => 'socks5h://proxy:9050'], 'socks5://proxy:9050'];
    }

    #[Test]
    #[DataProvider('exemptions')]
    public function no_proxy_names_what_is_reached_directly(string $host, string $list, bool $directly): void
    {
        $url = "https://{$host}/";
        $proxy = ['HTTPS_PROXY' => 'http://proxy:3128'];

        self::assertSame($directly, self::proxyOf($url, $proxy + ['NO_PROXY' => $list]) === null);
        self::assertSame($directly, self::proxyOf($url, $proxy + ['NO_PROXY' => 'other.test', 'no_proxy' => $list]) === null, 'lower case comes first');
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function exemptions(): iterable
    {
        foreach ([
            ['example.test', '*', true],
            ['example.test', 'example.test', true],
            ['Example.Test', 'EXAMPLE.test', true],
            ['example.test.', 'example.test', true],
            ['example.test', 'example.test.', true],
            ['www.example.test', 'example.test', true],
            ['www.example.test', '.example.test', true],
            ['example.test', '.example.test', true],
            ['nonexample.test', 'example.test', false],
            ['example.test', 'www.example.test', false],
            ['example.test', '*.example.test', false],
            ['example.test', 'a.test,*', false],
            ['example.test', 'example.test:443', false],
            ['example.test', '.', false],
            ['example.test', ',', false],
            ['example.test', 'a.test,example.test', true],
            ['example.test', ' a.test ,, , example.test ', true],
            ['example.test', "a.test\t,example.test", true],
            // after a blank without a comma libcurl reads no further
            ['example.test', 'a.test example.test', false],
            ['example.test', 'a.test b.test,example.test', false],
            ['example.test', 'example.test a.test', true],
            ['127.0.0.1', '127.0.0.1', true],
            ['127.0.0.1', '127.0.0.0/8', true],
            ['127.0.0.1', '0.0.0.0/0', true],
            ['127.0.0.1', '10.0.0.0/8', false],
            ['127.0.0.1', '127.0.0.1/33', false],
            ['127.0.0.1', '127.0.0.1/', false],
            ['127.0.0.1', '127.0.0.1/8x', false],
            ['127.0.0.1', '127.0.0', false],
            ['127.0.0.1', '0.0.1', false],
            ['127.0.0.1', '::/0', false],
            ['10.0.1.200', '10.0.1.128/25', true],
            ['10.0.1.200', '10.0.1.0/25', false],
            ['[::1]', '::1', true],
            ['[::1]', '[::1]', false],
            ['[fd00::12:1]', 'fd00::12:0/127', true],
            ['[fd00::12:1]', 'fd00::12:2/127', false],
        ] as [$host, $list, $directly]) {
            yield json_encode([$host, $list], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) => [$host, $list, $directly];
        }
    }

    #[Test]
    public function credentials_are_told_apart_and_decoded(): void
    {
        self::assertSame(
            [CURLOPT_PROXY => 'http://proxy:3128', CURLOPT_PROXYUSERNAME => 'us e+r', CURLOPT_PROXYPASSWORD => 'p+@:/ss'],
            self::proxyOf('https://example.test/', ['HTTPS_PROXY' => 'http://us%20e+r:p+%40%3A%2Fss@proxy:3128']),
        );
        self::assertSame(
            [CURLOPT_PROXY => 'http://proxy:3128', CURLOPT_PROXYUSERNAME => 'user', CURLOPT_PROXYPASSWORD => '0'],
            self::proxyOf('https://example.test/', ['HTTPS_PROXY' => 'user:0@proxy:3128']),
        );
    }

    /** Never spoken to in another way than it is named: in clear, for one. */
    #[Test]
    public function a_proxy_the_server_cannot_use_is_said_without_its_password(): void
    {
        foreach (['https://u:hidden@proxy:443' => 'by https,', 'socks4://u:hidden@proxy' => 'by socks4,', 'http://u:hidden@proxy:99999' => 'has no address that can be read', 'http://' => 'has no address', 'http://hidden@proxy' => 'a user and no password'] as $value => $says) {
            try {
                self::proxyOf('https://example.test/', ['HTTPS_PROXY' => $value]);
                self::fail("{$value} was taken");
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString($says, $e->getMessage());
                self::assertStringNotContainsString('hidden', $e->getMessage());
            }
            self::assertNull(self::proxyOf('https://example.test/', ['HTTPS_PROXY' => $value, 'NO_PROXY' => 'example.test']), 'not asked, not refused');
        }
    }

    /**
     * @param array<string, string> $env
     * @return array<int, string>|null
     */
    private static function proxyOf(string $url, array $env): ?array
    {
        foreach (self::NAMES as $name) {
            putenv(isset($env[$name]) ? "{$name}={$env[$name]}" : $name);
        }

        return EnvironmentProxy::of($url)?->curlOptions();
    }
}
