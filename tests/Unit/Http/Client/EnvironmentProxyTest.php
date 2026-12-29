<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http\Client;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\EnvironmentProxy;

/**
 * The environment read as libcurl 8.24 reads it. The rows were compared with libcurl itself, and so were 4500 random ones,
 * on 2026-12-29; {@see \Semitexa\Core\Tests\Integration\Http\CurlHttpClientProxyTest} compares a few on every run.
 */
final class EnvironmentProxyTest extends TestCase
{
    private const NAMES = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY', 'ftp_proxy'];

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
        yield 'an address without a scheme is of http' => ['example.test/x', ['http_proxy' => 'http://proxy:3128', 'HTTPS_PROXY' => 'http://other:1'], 'http://proxy:3128'];
        yield 'an address with another in it, and no scheme of its own' => ['example.test/?next=https://other.test/', ['http_proxy' => 'http://proxy:3128', 'HTTPS_PROXY' => 'http://other:1'], 'http://proxy:3128'];
        yield 'one slash after the scheme' => ['https:/example.test/', ['HTTPS_PROXY' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'three slashes after the scheme' => ['https:///example.test/', ['HTTPS_PROXY' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'a web socket by the one of http' => ['ws://example.test/', ['http_proxy' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'a web socket under tls by the one of https' => ['wss://example.test/', ['HTTPS_PROXY' => 'http://proxy:3128'], 'http://proxy:3128'];
        yield 'another scheme by its own' => ['ftp://example.test/', ['ftp_proxy' => 'http://proxy:3128', 'http_proxy' => 'http://other:1'], 'http://proxy:3128'];
        yield 'a file has none' => ['file:///etc/hostname', ['ALL_PROXY' => 'http://proxy:3128'], null];
        yield 'a proxy by its number' => ['https://example.test/', ['HTTPS_PROXY' => 'http://10.0.0.1:3128'], 'http://10.0.0.1:3128'];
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
            ['127.1', '127.0.0.1', true],
            ['127.0.258', '127.0.1.2', true],
            ['2130706433', '127.0.0.1', true],
            ['0x7F.1', '127.0.0.0/8', true],
            ['0177.0.0.01', '127.0.0.1', true],
            ['127.1', '127.1', false],
            ['127.0.0.1.', '127.0.0.0/8', true],
            ['127.1.', '127.0.0.1', true],
            ['127.0.0.1.', '.0.0.1', false],
            ['127.0.0.1..', '127.0.0.0/8', false],
            ['127.0.0.1%2e', '127.0.0.0/8', true],
            ['example%2Etest', 'example.test', true],
            ['256.1', '0.0.0.0/0', false],
            ['1.2.3.256', '0.0.0.0/0', false],
            ['4294967296', '0.0.0.0/0', false],
            ['1.2.3.4.0', '0.0.0.0/0', false],
            ['08.1', '0.0.0.0/0', false],
            ['0x.1', '0.0.0.0/0', false],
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

    /** A path means nothing here, and is no mistake as long as it has no sign of credentials in it. */
    #[Test]
    public function what_stands_after_the_address_is_left_out(): void
    {
        foreach (['http://user:p%40ss@proxy:3128', 'http://user:p%40ss@proxy:3128/', 'user:p%40ss@proxy:3128/?x#y'] as $value) {
            self::assertSame(
                [CURLOPT_PROXY => 'http://proxy:3128', CURLOPT_PROXYUSERNAME => 'user', CURLOPT_PROXYPASSWORD => 'p@ss'],
                self::proxyOf('https://example.test/', ['HTTPS_PROXY' => $value]),
                $value,
            );
        }
    }

    /** Never spoken to in another way than it is named: in clear, for one. */
    #[Test]
    public function a_proxy_the_server_cannot_use_is_said_without_its_password(): void
    {
        $long = str_repeat('l', 251);
        foreach (['https://u:hidden@proxy:443' => 'by https,', 'socks4://u:hidden@proxy' => 'by socks4,', 'http://u:hidden@proxy:99999' => 'has no address that can be read', 'http://' => 'has no address', 'http://hidden@proxy' => 'a user and no password', 'http://:hidden@proxy' => 'or the other way round',
            // One sign of the address mistyped, and its "host" is all of it.
            'user:hidden%40proxy' => 'has no address', 'http://user:hidden:proxy:3128' => 'has no address', 'http://user:hidden%40proxy:3128' => 'has no address', 'http://user\\hidden' => 'has no address', 'http://user hidden' => 'has no address', 'http://user%3Ahidden' => 'has no address',
            // The address ends at a sign of the password, and a piece of that is its "host" or its port.
            'http://user:pa@hidden/x@proxy:3128' => 'has no address', 'user:pa@hidden?x@proxy:3128' => 'has no address', 'socks5h://user:pa@hidden#@proxy' => 'has no address', 'http://hidden/x:pa@proxy' => 'has no address', 'http://user:75/hidden@proxy' => 'has no address', 'http://user:pa@hidden/x%40proxy:3128' => 'has no address',
            'http://hidden:' . $long . '@proxy' => 'too long', 'socks5://' . $long . ':hidden@proxy' => 'too long', 'socks5://hidden:' . $long . '@proxy' => 'too long',
            'http://hidden:p%00w@proxy' => 'a NUL byte', 'socks5://p%00w:hidden@proxy' => 'a NUL byte', 'http://u:hidden@[fd00::1]:3128' => 'by an IPv6 address'] as $value => $says) {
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

    /** NO_PROXY and whoever let the call go have judged the address; the hook tells an HTTP proxy the host of the header instead. */
    #[Test]
    #[TestWith(['http://example.test/', '', true])]
    #[TestWith(['http://example.test/', 'Example.test', true])]
    #[TestWith(['http://example.test/', 'example.test:80', true])]
    #[TestWith(['http://example.test:8080/', 'example.test', true])]
    #[TestWith(['http://example.test:8080/', 'example.test:8080', true])]
    #[TestWith(['http://example.test:8080/', 'example.test:80', false])]
    #[TestWith(['http://example.test/', 'other.test', false])]
    #[TestWith(['https://example.test/', 'other.test', true])]
    #[TestWith(['http://example.test/', 'other.test', true, 'socks5://proxy'])]
    #[TestWith(['http://[fd00::9]/', '', true])]
    #[TestWith(['http://[fd00::9]:8080/', '[fd00::9]:8080', true])]
    #[TestWith(['http://[fd00::9]:8080/', '[fd00::9]', false])]
    #[TestWith(['http://[fd00::9]:8080/', '', false])]
    #[TestWith(['http://[fd00::9]:8080/', '[fd00::9]:8080', false, 'http://proxy', 'HOST'])] // the hook does not see it, and would ask for port 80
    #[TestWith(['http://[fd00::9]:8080/', '[fd00::9]:8080', true, 'http://proxy', 'Host'])]
    public function a_host_header_of_another_site_does_not_lead_there(string $url, string $header, bool $goes, string $proxy = 'http://proxy', string $as = 'host'): void
    {
        self::proxyOf('', ['http_proxy' => $proxy, 'https_proxy' => $proxy]); // sets them
        if (!$goes) {
            $this->expectException(\UnexpectedValueException::class);
        }

        self::assertNotNull(EnvironmentProxy::of($url, $header === '' ? [] : ['Accept' => ['other.test'], $as => [$header]]));
    }

    /** The last one is what the hook takes. */
    #[Test]
    public function every_host_header_of_a_request_is_looked_at(): void
    {
        self::proxyOf('http://example.test/', ['http_proxy' => 'http://proxy']);
        self::assertNotNull(EnvironmentProxy::of('http://example.test/', ['Host' => ['example.test', 'example.test:80'], 'HOST' => ['Example.test']]));

        foreach ([['Host' => ['example.test', 'other.test']], ['Host' => ['example.test'], 'host' => ['other.test']], ['Host' => [], 'host' => ['other.test']], ['Host' => ['', 'other.test']], ['Host' => ['other.test', 'example.test']]] as $headers) {
            try {
                EnvironmentProxy::of('http://example.test/', $headers);
                self::fail(json_encode($headers, JSON_THROW_ON_ERROR) . ' was taken');
            } catch (\UnexpectedValueException $e) {
                self::assertStringContainsString('the Host header of another site', $e->getMessage());
            }
        }
    }

    /** Of two spellings the hook keeps the last header only, and where it does not see that one it asks for port 80. */
    #[Test]
    public function a_host_header_that_the_hook_sees_does_not_vouch_for_one_after_it(): void
    {
        self::proxyOf('', ['http_proxy' => 'http://proxy']);
        self::assertNotNull(EnvironmentProxy::of('http://[::1]:81/', ['HOST' => ['[::1]:81'], 'Host' => ['[::1]:81']]));

        $this->expectExceptionMessage('would be asked for port 80');
        EnvironmentProxy::of('http://[::1]:81/', ['Host' => ['[::1]:81'], 'HOST' => ['[::1]:81']]);
    }

    /** A caller may be in the middle of its own strtok(). */
    #[Test]
    public function reading_no_proxy_leaves_a_split_of_the_caller_alone(): void
    {
        $first = strtok('one two', ' ');
        self::proxyOf('https://example.test/', ['HTTPS_PROXY' => 'http://proxy', 'NO_PROXY' => 'a.test,b.test']);

        self::assertSame(['one', 'two'], [$first, strtok(' ')]);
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
