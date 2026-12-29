<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Integration\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Core\Tests\Support\MakesCertificates;
use Swoole\Coroutine;
use Swoole\Coroutine\Http\Server;
use Swoole\Http\Request;
use Swoole\Http\Response;
use Swoole\Runtime;
use Symfony\Component\Process\Process;

/**
 * A host whose only way out is the proxy in HTTPS_PROXY: libcurl read it in the console, and inside the server, where curl
 * is Swoole's hook, nobody did, so every call ended in "Could not resolve host".
 */
final class CurlHttpClientProxyTest extends TestCase
{
    use MakesCertificates;

    private const NAMES = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY', 'ftp_proxy', 'SSL_CERT_FILE'];

    /** The address ends at the sign in the password, and `hidden.localhost` is taken for the proxy's name. */
    private const CUT_SHORT = 'http://user:pa@hidden.localhost:1/x@proxy.localhost:3128';

    private string $dir;
    private Process $proxy;
    private int $port = 0;

    /** @var array<string, string|false> the process's own */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->before[$name] = getenv($name);
            putenv($name);
        }
        $this->dir = sys_get_temp_dir() . '/semitexa-proxy-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->proxy = new Process([PHP_BINARY, \dirname(__DIR__, 2) . '/Fixtures/proxy.php', $this->dir . '/asked']);
        $this->proxy->setTimeout(null);
        $this->proxy->start();
        $this->proxy->waitUntil(function (string $type, string $said): bool {
            $this->port = (int) $said;

            return true;
        });
    }

    protected function tearDown(): void
    {
        $this->proxy->stop(1);
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return iterable<string, array{bool}> */
    public static function places(): iterable
    {
        yield 'in the console' => [false];
        yield 'inside the server' => [true];
    }

    #[Test]
    #[DataProvider('places')]
    public function a_call_goes_through_the_proxy_of_the_environment(bool $hooked): void
    {
        putenv("http_proxy=http://127.0.0.1:{$this->port}");
        self::assertSame('by the proxy', $this->get($hooked, 'http://nobody-knows.invalid/x?y=1'));
        $asked = $this->asked();
        self::assertMatchesRegularExpression('#^GET http://nobody-knows\.invalid(:80)?/x\?y=1 HTTP/1\.1\r\n#', $asked);
        self::assertStringNotContainsStringIgnoringCase('Proxy-Authorization', $asked);

        putenv("http_proxy=http://us%20er:p+%40ss@127.0.0.1:{$this->port}");
        self::assertSame('by the proxy', $this->get($hooked, 'http://nobody-knows.invalid/'));
        self::assertStringContainsString('Proxy-Authorization: Basic ' . base64_encode('us er:p+@ss') . "\r\n", $this->asked());
    }

    /**
     * tk-http-hook-reads-a-one-slash-address-another-way: the proxy was chosen for `https:/host`, and the hook called `http://https:/`.
     */
    #[Test]
    #[TestWith([false, 'http:/'])]
    #[TestWith([true, 'http:/'])]
    #[TestWith([false, 'http:///'])]
    #[TestWith([true, 'http:///'])]
    #[TestWith([true, 'HTTP:/'])]
    public function an_address_with_another_number_of_slashes_is_the_same_address(bool $hooked, string $written): void
    {
        self::assertSame('directly', $this->get($hooked, "{$written}127.0.0.1:{$this->port}/x"));
        self::assertStringStartsWith("GET /x HTTP/1.1\r\n", $this->asked());

        putenv("http_proxy=http://127.0.0.1:{$this->port}");
        self::assertSame('by the proxy', $this->get($hooked, "{$written}nobody-knows.invalid/x"));
        self::assertMatchesRegularExpression('#^GET http://nobody-knows\.invalid(:80)?/x HTTP/1\.1\r\n#', $this->asked());

        putenv("https_proxy=http://127.0.0.1:{$this->port}");
        $this->failure($hooked, str_ireplace('http', 'https', $written) . 'nobody-knows.invalid/');
        self::assertStringStartsWith("CONNECT nobody-knows.invalid:443 HTTP/1.1\r\n", $this->asked());
    }

    /** Who has the name looked up differs with the console: there it is so by socks5h alone. */
    #[Test]
    #[DataProvider('places')]
    public function a_call_goes_through_a_socks_proxy(bool $hooked): void
    {
        putenv("http_proxy=socks5h://127.0.0.1:{$this->port}");
        self::assertSame('by the proxy', $this->get($hooked, 'http://nobody-knows.invalid/x'));
        self::assertStringStartsWith("SOCKS5 nobody-knows.invalid:80\r\nGET /x HTTP/1.1\r\n", $this->asked());

        $password = str_repeat('p', 250);
        putenv("http_proxy=socks5h://us%20er:{$password}@127.0.0.1:{$this->port}");
        self::assertSame('by the proxy', $this->get($hooked, 'http://nobody-knows.invalid/'));
        self::assertStringStartsWith("SOCKS5 us er:{$password}@nobody-knows.invalid:80\r\n", $this->asked());
    }

    /** Swoole would send a part of the one, leave out the other and go directly, or have the proxy ask another site. */
    #[Test]
    public function what_would_go_another_way_inside_the_server_is_refused_there(): void
    {
        $here = "127.0.0.1:{$this->port}";
        putenv('http_proxy=http://u:' . str_repeat('p', 253) . "@{$here}");
        self::assertSame('by the proxy', $this->get(true, 'http://nobody-knows.invalid/'));
        self::assertStringContainsString('Proxy-Authorization: Basic ' . base64_encode('u:' . str_repeat('p', 253)) . "\r\n", $this->asked());

        foreach (["http_proxy=http://u:" . str_repeat('p', 254) . "@{$here}", "http_proxy=socks5://u:" . str_repeat('p', 251) . "@{$here}"] as $setting) {
            putenv($setting);
            self::assertStringContainsString('too long', $this->failure(true, "http://{$here}/")->getMessage());
        }

        putenv("http_proxy=http://{$here}");
        foreach ([['Host' => 'other.invalid'], ['host' => 'nobody-knows.invalid:81']] as $headers) {
            self::assertStringContainsString('the Host header of another site', $this->failure(true, 'http://nobody-knows.invalid/', $headers)->getMessage());
        }
        $two = new HttpRequest('GET', 'http://nobody-knows.invalid/', ['Host' => ['nobody-knows.invalid'], 'host' => ['other.invalid']]);
        $this->inTheServer(static function () use ($two): void {
            try {
                (new CurlHttpClient())->send($two, new HttpCallOptions(timeout: 5.0));
                self::fail('it was sent');
            } catch (HttpTransportException $e) {
                self::assertStringContainsString('the Host header of another site', $e->getMessage());
            }
        });
        self::assertFileDoesNotExist($this->dir . '/asked');

        self::assertSame('by the proxy', $this->get(true, 'http://[fd00::9]:81/', headers: ['Host' => '[fd00::9]:81']));
        self::assertStringStartsWith('GET http://[fd00::9]:81/ ', $this->asked());
        self::assertSame('by the proxy', $this->get(true, 'http://nobody-knows.invalid:81/', headers: ['Host' => 'Nobody-Knows.invalid:81']));
        self::assertMatchesRegularExpression('#^GET http://nobody-knows\.invalid:81/ #i', $this->asked());
    }

    #[Test]
    #[DataProvider('places')]
    public function a_call_that_shall_not_goes_directly(bool $hooked): void
    {
        $site = "http://127.0.0.1:{$this->port}/";
        putenv("http_proxy=http://127.0.0.1:{$this->port}");
        self::assertSame('by the proxy', $this->get($hooked, $site));
        self::assertSame('directly', $this->get($hooked, $site, new HttpCallOptions(noProxy: true)));

        // The address was checked: a proxy would look the name up again by itself.
        self::assertSame('directly', $this->get($hooked, "http://checked.invalid:{$this->port}/", new HttpCallOptions(pinnedResolve: ["checked.invalid:{$this->port}:127.0.0.1"])));

        putenv('NO_PROXY=example.test,127.0.0.0/8');
        self::assertSame('directly', $this->get($hooked, $site));

        // Nor is one looked at that could not be used.
        putenv('NO_PROXY');
        foreach (['socks4://127.0.0.1:1', 'http://user:a/b@127.0.0.1:1'] as $unusable) {
            putenv("http_proxy={$unusable}");
            self::assertSame('directly', $this->get($hooked, $site, new HttpCallOptions(noProxy: true)));
        }
    }

    #[Test]
    #[DataProvider('places')]
    public function a_proxy_that_refuses_or_is_not_there_is_no_answer_of_the_site(bool $hooked): void
    {
        putenv("HTTPS_PROXY=http://127.0.0.1:{$this->port}");
        $refused = $this->failure($hooked, 'https://nobody-knows.invalid/');
        self::assertStringStartsWith("CONNECT nobody-knows.invalid:443 HTTP/1.1\r\n", $this->asked());
        self::assertSame(HttpTransportKind::Connect, $refused->kind, $refused->getMessage());

        $this->proxy->stop(1);
        self::assertSame(HttpTransportKind::Connect, $this->failure($hooked, 'https://nobody-knows.invalid/')->kind);
    }

    #[Test]
    #[DataProvider('places')]
    public function an_address_of_a_proxy_that_cannot_be_read_is_said_without_its_password(bool $hooked): void
    {
        // Two have no @, for a mistyped one; the text about the last two ends inside them.
        $long = str_repeat('hidden', 60);
        foreach (['http://user:hidden@proxy.invalid:99999', "ftp://user:hid'den@hidden@proxy.invalid", 'http://user:hidden%40proxy:3128', 'user:hidden',
            "http://user:{$long}@proxy.invalid:99999", "ftp://user:hid'den{$long}@proxy.invalid"] as $address) {
            putenv("HTTPS_PROXY={$address}");
            $failure = $this->failure($hooked, 'https://nobody-knows.invalid/');
            self::assertStringContainsString('proxy', $failure->getMessage());
            self::assertStringNotContainsString('hidden', (string) $failure);
            self::assertStringNotContainsString("hid'den", (string) $failure);
        }

        // The address ends at the sign, and what is before it was looked up as the proxy's name. Nothing is asked now.
        foreach (['http://user:pa@hidden/x@proxy.invalid', 'user:pa@hidden?x@proxy.invalid', 'https://hidden#x:pa@proxy.invalid'] as $address) {
            putenv("HTTPS_PROXY={$address}");
            $failure = $this->failure($hooked, 'https://nobody-knows.invalid/');
            self::assertSame([HttpTransportKind::Protocol, 'the proxy that the environment names has no address that can be read'], [$failure->kind, $failure->detail]);
            self::assertStringNotContainsString('hidden', (string) $failure);
        }

        // Why it cannot be is still said.
        putenv('HTTPS_PROXY=http://user:hidden@proxy.invalid:99999');
        self::assertStringContainsString($hooked ? 'has no address that can be read' : "'***': Port number", $this->failure($hooked, 'https://nobody-knows.invalid/')->getMessage());
    }

    /**
     * libcurl, left to find the proxy by itself, found one where the check before it had seen none.
     *
     * @param array<string, string> $settings
     */
    #[Test]
    #[TestWith(['127.0.0.1:9/?next=https://example.test/', ['http_proxy' => self::CUT_SHORT]])]
    #[TestWith(['https:/127.0.0.1:9/', ['HTTPS_PROXY' => self::CUT_SHORT]])]
    #[TestWith(['https:///127.0.0.1:9/', ['https_proxy' => self::CUT_SHORT]])]
    #[TestWith(["http://\u{df}.localhost:9/", ['http_proxy' => self::CUT_SHORT, 'NO_PROXY' => "\u{df}.localhost"]])]
    #[TestWith(['ws://127.0.0.1:9/', ['http_proxy' => self::CUT_SHORT]])]
    #[TestWith(['ftp://127.0.0.1:9/', ['ftp_proxy' => self::CUT_SHORT]])]
    public function no_way_of_writing_an_address_leads_past_the_check_in_the_console(string $url, array $settings): void
    {
        foreach ($settings as $name => $value) {
            putenv("{$name}={$value}");
        }
        try {
            (new CurlHttpClient())->get($url, options: new HttpCallOptions(timeout: 5.0, httpOnly: false));
            self::fail("{$url} answered");
        } catch (HttpTransportException $e) {
            self::assertNotSame('', $e->detail);
            self::assertStringNotContainsString('hidden', $e->detail);
        }
    }

    /** In clear, its password would go to whoever listens. */
    #[Test]
    public function a_proxy_spoken_to_by_tls_is_refused_inside_the_server_and_its_password_is_not_said(): void
    {
        putenv("HTTPS_PROXY=https://user:hidden@127.0.0.1:{$this->port}");
        $failure = $this->failure(true, 'https://nobody-knows.invalid/');

        self::assertSame(HttpTransportKind::Protocol, $failure->kind);
        self::assertStringContainsString('only http and socks5 can be', $failure->getMessage());
        self::assertStringNotContainsString('hidden', (string) $failure);
        self::assertFileDoesNotExist($this->dir . '/asked');
    }

    /** The proxy only passes the bytes on: who the site is, is still checked. */
    #[Test]
    public function the_certificate_is_checked_through_the_proxy(): void
    {
        [$caCert, $caKey] = $this->certificate('Semitexa Test CA', null, null, true);
        file_put_contents($this->dir . '/ca.pem', $caCert);
        $this->writePair('good', ...$this->certificate('site.test', $caCert, $caKey));
        $this->writePair('other-host', ...$this->certificate('other.test', $caCert, $caKey));
        $this->writePair('untrusted', ...$this->certificate('site.test', null, null));
        putenv('SSL_CERT_FILE=' . $this->dir . '/ca.pem');
        putenv("HTTPS_PROXY=http://127.0.0.1:{$this->port}");

        $outcomes = [];
        $this->inTheServer(function () use (&$outcomes): void {
            foreach (['good', 'other-host', 'untrusted'] as $name) {
                $site = new Server('127.0.0.1', 0, true);
                $site->set(['ssl_cert_file' => $this->dir . "/{$name}.crt", 'ssl_key_file' => $this->dir . "/{$name}.key"]);
                $site->handle('/', static function (Request $request, Response $response): void {
                    $response->end('the site: ' . $request->rawContent());
                });
                $port = $site->port;
                self::assertIsInt($port);
                Coroutine::create(static fn () => $site->start());
                try {
                    $outcomes[$name] = (new CurlHttpClient())->postJson("https://site.test:{$port}/", ['a' => 1], [], new HttpCallOptions(timeout: 5))->body;
                } catch (HttpTransportException $e) {
                    $outcomes[$name] = $e->kind->name . ' ' . $e->detail;
                } finally {
                    $site->shutdown();
                }
                self::assertStringStartsWith("CONNECT site.test:{$port} HTTP/1.1\r\n", $this->asked());
            }
        });

        self::assertSame(['good' => 'the site: {"a":1}', 'other-host' => 'Connect SSL verify failed', 'untrusted' => 'Connect SSL verify failed'], $outcomes);
    }

    /** @param array<string, string> $headers */
    private function get(bool $hooked, string $url, HttpCallOptions $options = new HttpCallOptions(timeout: 5.0), array $headers = []): string
    {
        $body = '';
        $call = static function () use ($url, $headers, $options, &$body): void {
            $body = (new CurlHttpClient())->get($url, $headers, $options)->body;
        };
        $hooked ? $this->inTheServer($call) : $call();

        return $body;
    }

    /** @param array<string, string> $headers */
    private function failure(bool $hooked, string $url, array $headers = []): HttpTransportException
    {
        try {
            $this->get($hooked, $url, headers: $headers);
        } catch (HttpTransportException $e) {
            return $e;
        }
        self::fail("{$url} answered");
    }

    /** What the proxy was asked since the last time. */
    private function asked(): string
    {
        $asked = (string) file_get_contents($this->dir . '/asked');
        unlink($this->dir . '/asked');
        self::assertNotSame('', $asked);

        return $asked;
    }

    private function inTheServer(\Closure $do): void
    {
        $failed = null;
        $hooks = Runtime::getHookFlags();
        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
        try {
            Coroutine\run(static function () use ($do, &$failed): void {
                try {
                    $do();
                } catch (\Throwable $e) {
                    $failed = $e;
                }
            });
        } finally {
            Runtime::enableCoroutine(0);
            Coroutine::set(['hook_flags' => $hooks ?: SWOOLE_HOOK_ALL]); // as before; {@see CurlHttpClientCoroutineTest} says why
        }
        if ($failed !== null) {
            throw $failed;
        }
    }
}
