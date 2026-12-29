<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Integration\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\HttpCallOptions;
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

    private const NAMES = ['http_proxy', 'HTTP_PROXY', 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY', 'SSL_CERT_FILE'];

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
        putenv('http_proxy=socks4://127.0.0.1:1');
        self::assertSame('directly', $this->get($hooked, $site, new HttpCallOptions(noProxy: true)));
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
        foreach (['http://user:hidden@proxy.invalid:99999', "ftp://user:hid'den@hidden@proxy.invalid"] as $address) {
            putenv("HTTPS_PROXY={$address}");
            $failure = (string) $this->failure($hooked, 'https://nobody-knows.invalid/');
            self::assertStringContainsString('proxy', $failure);
            self::assertStringNotContainsString('hidden', $failure);
            self::assertStringNotContainsString("hid'den", $failure);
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
                } catch (HttpTransportException) {
                    $outcomes[$name] = 'refused';
                } finally {
                    $site->shutdown();
                }
                self::assertStringStartsWith("CONNECT site.test:{$port} HTTP/1.1\r\n", $this->asked());
            }
        });

        self::assertSame(['good' => 'the site: {"a":1}', 'other-host' => 'refused', 'untrusted' => 'refused'], $outcomes);
    }

    private function get(bool $hooked, string $url, HttpCallOptions $options = new HttpCallOptions(timeout: 5.0)): string
    {
        $body = '';
        $call = static function () use ($url, $options, &$body): void {
            $body = (new CurlHttpClient())->get($url, [], $options)->body;
        };
        $hooked ? $this->inTheServer($call) : $call();

        return $body;
    }

    private function failure(bool $hooked, string $url): HttpTransportException
    {
        try {
            $this->get($hooked, $url);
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
            Coroutine::set(['hook_flags' => SWOOLE_HOOK_ALL]);
        }
        if ($failed !== null) {
            throw $failed;
        }
    }
}
