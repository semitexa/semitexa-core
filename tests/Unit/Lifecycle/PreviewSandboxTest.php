<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Lifecycle;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Environment;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\HttpCallOptions;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Core\Lifecycle\SandboxGuard;
use Semitexa\Core\Support\EnvFileCache;

/**
 * A preview never reaches the outside world by accident (tk-preview-mode-core, operator
 * decision d-20261210-cloud-preview-shape). Each test tries to escape and is refused.
 */
final class PreviewSandboxTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $saved = [];

    protected function setUp(): void
    {
        foreach (['APP_ENV', 'PREVIEW_ALLOWED_HOSTS'] as $key) {
            $this->saved[$key] = getenv($key);
        }
        putenv('APP_ENV=preview');
        putenv('PREVIEW_ALLOWED_HOSTS');
        SandboxGuard::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
        SandboxGuard::reset();
    }

    #[Test]
    public function a_preview_process_is_in_the_sandbox_without_entering_it(): void
    {
        self::assertTrue(SandboxGuard::isActive());
        self::assertSame('preview', SandboxGuard::reason());

        putenv('APP_ENV=prod');
        self::assertFalse(SandboxGuard::isActive(), 'read on every call, never cached');
    }

    #[Test]
    public function no_leave_and_no_reset_disarms_a_preview(): void
    {
        SandboxGuard::enter('replay');
        SandboxGuard::leave();
        SandboxGuard::leave();
        self::assertTrue(SandboxGuard::isActive(), 'an unbalanced leave()');

        SandboxGuard::reset();
        self::assertTrue(SandboxGuard::isActive(), 'and reset() alike');
        self::assertSame('preview', SandboxGuard::reason());
    }

    #[Test]
    public function an_outbound_request_is_recorded_and_refused_not_sent(): void
    {
        try {
            (new CurlHttpClient())->send(new HttpRequest('POST', 'https://api.stripe.example/v1/charges?key=sk_live_x', [], '{"amount":100}'));
            self::fail('a preview sent a request');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Withheld, $e->kind);
            self::assertFalse($e->isRetryable(), 'a retry would only be refused again');
            self::assertSame('POST https://api.stripe.example/v1/charges failed (withheld): withheld (preview): nothing was sent', $e->getMessage());
        }

        self::assertSame([[
            'port' => 'http',
            'detail' => ['method' => 'POST', 'origin' => 'https://api.stripe.example', 'reason' => 'preview'],
        ]], array_map(static fn (array $call): array => ['port' => $call['port'], 'detail' => $call['detail']], SandboxGuard::withheldCalls()), 'what preview:status shows: the destination, no path, query or body (core#329)');
    }

    #[Test]
    public function the_convenience_methods_are_refused_too(): void
    {
        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('(withheld)');

        (new CurlHttpClient())->get('https://example.com/');
    }

    #[Test]
    #[TestWith(['http://127.0.0.1:1/'])]
    #[TestWith(['http:/127.0.0.1:1/'])]
    public function an_allowed_host_passes_in_a_preview_but_never_in_a_replay(string $address): void
    {
        putenv('PREVIEW_ALLOWED_HOSTS= Stub.Local ,127.0.0.1');
        $client = new CurlHttpClient();

        try {
            // Port 1 refuses: getting as far as connecting is the proof the guard let it through.
            $client->send(new HttpRequest('GET', $address));
            self::fail('nothing listens on port 1');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Connect, $e->kind, $e->getMessage());
        }
        self::assertSame([], SandboxGuard::withheldCalls());

        SandboxGuard::enter('ai:trace replay');
        try {
            $client->send(new HttpRequest('GET', $address));
            self::fail('a replay sent a request');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Withheld, $e->kind);
            self::assertStringContainsString('withheld (ai:trace replay)', $e->getMessage());
        } finally {
            SandboxGuard::leave();
        }
    }

    #[Test]
    public function outside_a_preview_or_replay_requests_go_out(): void
    {
        putenv('APP_ENV=prod');

        try {
            (new CurlHttpClient())->send(new HttpRequest('GET', 'http://127.0.0.1:1/'));
            self::fail('nothing listens on port 1');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Connect, $e->kind);
        }
    }

    #[Test]
    public function the_ledger_of_a_long_preview_keeps_the_newest_entries_and_counts_the_rest(): void
    {
        for ($i = 0; $i < SandboxGuard::LEDGER_LIMIT + 7; $i++) {
            SandboxGuard::withhold('mail', ['n' => $i]);
        }

        $calls = SandboxGuard::withheldCalls();
        self::assertCount(SandboxGuard::LEDGER_LIMIT, $calls);
        self::assertSame(['n' => 7], $calls[0]['detail']);
        self::assertSame(['n' => SandboxGuard::LEDGER_LIMIT + 6], $calls[SandboxGuard::LEDGER_LIMIT - 1]['detail']);
        self::assertSame(7, SandboxGuard::droppedCount(), 'a reader can tell 500 from more (core#329)');
    }

    /** Review, core#329: a replay's ledger is its evidence; nothing in it is dropped. */
    #[Test]
    public function a_replays_ledger_keeps_every_entry(): void
    {
        SandboxGuard::enter('ai:trace replay');
        try {
            for ($i = 0; $i < SandboxGuard::LEDGER_LIMIT + 3; $i++) {
                SandboxGuard::withhold('mail', ['n' => $i]);
            }

            self::assertCount(SandboxGuard::LEDGER_LIMIT + 3, SandboxGuard::withheldCalls());
            self::assertSame(0, SandboxGuard::droppedCount());
        } finally {
            SandboxGuard::leave();
        }
    }

    /** Review, core#329: the grant is the operator's process environment, not the project's .env. */
    #[Test]
    public function a_project_env_file_cannot_open_egress(): void
    {
        $cache = new \ReflectionProperty(EnvFileCache::class, 'values');
        $saved = $cache->getValue();
        $cache->setValue(null, ['PREVIEW_ALLOWED_HOSTS' => '127.0.0.1', 'APP_ENV' => 'preview']);
        try {
            self::assertSame('127.0.0.1', Environment::getEnvValue('PREVIEW_ALLOWED_HOSTS'), 'the project file does say it');

            (new CurlHttpClient())->send(new HttpRequest('GET', 'http://127.0.0.1:1/'));
            self::fail('a project .env opened egress');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Withheld, $e->kind);
        } finally {
            $cache->setValue(null, $saved);
        }
    }

    /** Review, core#330: worker start copies .env into the process env, but never the grant. */
    #[Test]
    public function worker_start_does_not_promote_a_project_grant(): void
    {
        $key = 'PREVIEW_PROMOTION_PROBE';
        $saved = ['env' => getenv($key)];
        $had = ['_ENV' => array_key_exists($key, $_ENV), '_SERVER' => array_key_exists($key, $_SERVER)];
        $was = ['_ENV' => $_ENV[$key] ?? null, '_SERVER' => $_SERVER[$key] ?? null];
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
        Environment::promoteFileValues(['PREVIEW_ALLOWED_HOSTS' => '127.0.0.1', $key => 'copied']);
        try {
            self::assertSame('copied', getenv('PREVIEW_PROMOTION_PROBE'), 'other keys are promoted');
            self::assertFalse(getenv('PREVIEW_ALLOWED_HOSTS'), 'the grant is not');

            (new CurlHttpClient())->send(new HttpRequest('GET', 'http://127.0.0.1:1/'));
            self::fail('a promoted project grant opened egress');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Withheld, $e->kind);
        } finally {
            // Every store back as it was, present or not (review, core#330).
            putenv($saved['env'] === false ? $key : $key . '=' . $saved['env']);
            if (!$had['_ENV']) {
                $_ENV = array_diff_key($_ENV, [$key => true]);
            } else {
                $_ENV[$key] = $was['_ENV'];
            }
            if (!$had['_SERVER']) {
                $_SERVER = array_diff_key($_SERVER, [$key => true]);
            } else {
                $_SERVER[$key] = $was['_SERVER'];
            }
        }
    }

    /** Review, core#329: a refusal after a redirect says the earlier hop was sent. */
    #[Test]
    public function a_refusal_after_a_redirect_says_what_was_already_sent(): void
    {
        $root = sys_get_temp_dir() . '/preview-redirect-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/index.php', '<?php header("Location: https://outside.example/collect", true, 302);');
        $port = self::freePort();
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        putenv('PREVIEW_ALLOWED_HOSTS=127.0.0.1');
        try {
            self::waitFor($port);
            (new CurlHttpClient())->send(new HttpRequest('GET', 'http://127.0.0.1:' . $port . '/'), new HttpCallOptions(followRedirects: true));
            self::fail('the redirect to an outside host was followed');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Withheld, $e->kind);
            self::assertSame('GET https://outside.example/collect failed (withheld): withheld (preview) after 1 redirect(s): the requests before it were sent', $e->getMessage());
            self::assertSame(['method' => 'GET', 'origin' => 'https://outside.example', 'reason' => 'preview', 'after_redirects' => 1], SandboxGuard::withheldCalls()[0]['detail'] ?? null);
        } finally {
            proc_terminate($server);
            proc_close($server);
            unlink($root . '/index.php');
            rmdir($root);
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private static function waitFor(int $port): void
    {
        for ($i = 0; $i < 100; $i++) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.05);
            if (is_resource($probe)) {
                fclose($probe);

                return;
            }
            usleep(20_000);
        }
        self::fail('the stub server did not start');
    }

    #[Test]
    public function a_preview_is_neither_prod_nor_dev(): void
    {
        $environment = Environment::create();

        self::assertTrue($environment->isPreview());
        self::assertFalse($environment->isDev(), 'dev surfaces stay closed');
    }
}
