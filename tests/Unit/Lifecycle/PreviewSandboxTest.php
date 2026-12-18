<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Lifecycle;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Environment;
use Semitexa\Core\Http\Client\CurlHttpClient;
use Semitexa\Core\Http\Client\HttpRequest;
use Semitexa\Core\Http\Client\HttpTransportKind;
use Semitexa\Core\Http\Exception\HttpTransportException;
use Semitexa\Core\Lifecycle\SandboxGuard;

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
            self::assertSame('POST https://api.stripe.example/v1/charges failed (withheld): withheld (preview): nothing leaves this process', $e->getMessage());
        }

        self::assertSame([[
            'port' => 'http',
            'detail' => ['method' => 'POST', 'url' => 'https://api.stripe.example/v1/charges', 'reason' => 'preview'],
        ]], array_map(static fn (array $call): array => ['port' => $call['port'], 'detail' => $call['detail']], SandboxGuard::withheldCalls()), 'what preview:status shows; no query string, no body');
    }

    #[Test]
    public function the_convenience_methods_are_refused_too(): void
    {
        $this->expectException(HttpTransportException::class);
        $this->expectExceptionMessage('(withheld)');

        (new CurlHttpClient())->get('https://example.com/');
    }

    #[Test]
    public function an_allowed_host_passes_in_a_preview_but_never_in_a_replay(): void
    {
        putenv('PREVIEW_ALLOWED_HOSTS= Stub.Local ,127.0.0.1');
        $client = new CurlHttpClient();

        try {
            // Port 1 refuses: getting as far as connecting is the proof the guard let it through.
            $client->send(new HttpRequest('GET', 'http://127.0.0.1:1/'));
            self::fail('nothing listens on port 1');
        } catch (HttpTransportException $e) {
            self::assertSame(HttpTransportKind::Connect, $e->kind, $e->getMessage());
        }
        self::assertSame([], SandboxGuard::withheldCalls());

        SandboxGuard::enter('ai:trace replay');
        try {
            $client->send(new HttpRequest('GET', 'http://127.0.0.1:1/'));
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
    public function the_ledger_of_a_long_preview_keeps_the_newest_entries(): void
    {
        for ($i = 0; $i < SandboxGuard::LEDGER_LIMIT + 7; $i++) {
            SandboxGuard::withhold('mail', ['n' => $i]);
        }

        $calls = SandboxGuard::withheldCalls();
        self::assertCount(SandboxGuard::LEDGER_LIMIT, $calls);
        self::assertSame(['n' => 7], $calls[0]['detail']);
        self::assertSame(['n' => SandboxGuard::LEDGER_LIMIT + 6], $calls[SandboxGuard::LEDGER_LIMIT - 1]['detail']);
    }

    #[Test]
    public function a_preview_is_neither_prod_nor_dev(): void
    {
        $environment = Environment::create();

        self::assertTrue($environment->isPreview());
        self::assertFalse($environment->isDev(), 'dev surfaces stay closed');
    }
}
