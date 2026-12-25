<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\MetricsHandler;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;
use Swoole\Http\Server;

/** Who reads /metrics: with a token whoever has it, without one this machine, and nobody a proxy on it speaks for. */
final class MetricsHandlerTest extends TestCase
{
    private const VARIABLES = ['SEMITEXA_METRICS_ENABLED', 'SEMITEXA_METRICS_TOKEN'];

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->environment[$name] = getenv($name);
        }
        putenv('SEMITEXA_METRICS_ENABLED=1');
        putenv('SEMITEXA_METRICS_TOKEN=');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    #[Test]
    public function this_machine_reads_them_and_no_other(): void
    {
        self::assertSame(200, $this->answer('127.0.0.1'));
        self::assertSame(200, $this->answer('::1', ['host' => 'localhost', 'accept' => '*/*', 'x-forwarded' => '1', 'not-via' => '1', 'viable' => '1']));
        self::assertSame(403, $this->answer('203.0.113.9'));
        self::assertSame(403, $this->answer(''));
    }

    /** @param array<string, string|list<string>> $headers as Swoole gives them */
    #[Test]
    #[DataProvider('passedOn')]
    public function what_a_proxy_on_this_machine_passes_on_is_somebody_else_s(array $headers): void
    {
        self::assertSame(403, $this->answer('127.0.0.1', ['host' => 'example.test'] + $headers));
    }

    /** @return iterable<string, array{array<string, string|list<string>>}> */
    public static function passedOn(): iterable
    {
        foreach (['x-forwarded-for', 'x-real-ip', 'forwarded', 'true-client-ip', 'cf-connecting-ip', 'x-forwarded-host', 'x-forwarded-server', 'x-forwarded-proto', 'via'] as $name) {
            yield $name => [[$name => '203.0.113.9']];
            // The visitor sent one, and the proxy added its own.
            yield $name . ', twice' => [[$name => ['198.51.100.7', '203.0.113.9']]];
        }
        yield 'one that says nothing' => [['x-forwarded-for' => '']];
        yield 'in another case' => [['X-Forwarded-For' => ['198.51.100.7', '203.0.113.9']]];
    }

    /** With a token it is the token that counts, wherever the request is from. */
    #[Test]
    public function a_token_lets_in_whoever_has_it_and_nobody_else(): void
    {
        putenv('SEMITEXA_METRICS_TOKEN=the-token');

        self::assertSame(200, $this->answer('203.0.113.9', ['x-metrics-token' => 'the-token', 'x-forwarded-for' => '198.51.100.7']));
        self::assertSame(403, $this->answer('127.0.0.1'));
        self::assertSame(403, $this->answer('127.0.0.1', ['x-metrics-token' => 'another']));
        self::assertSame(403, $this->answer('127.0.0.1', ['x-metrics-token' => ['the-token', 'the-token']]), 'one that comes twice is none');
    }

    #[Test]
    public function while_they_are_off_the_address_is_like_any_other(): void
    {
        putenv('SEMITEXA_METRICS_ENABLED=0');

        self::assertNull($this->answer('127.0.0.1'));
    }

    /** @param array<string, string|list<string>> $headers */
    private function answer(string $address, array $headers = []): ?int
    {
        $request = new SwooleRequest();
        $request->server = ['request_method' => 'GET', 'request_uri' => '/metrics', 'remote_addr' => $address];
        $request->header = $headers;
        $response = new class extends SwooleResponse {
            public ?int $code = null;

            public function status(int $http_code, string $reason = ''): bool
            {
                $this->code = $http_code;

                return true;
            }

            public function header(string $key, string|array $value, bool $format = true): bool
            {
                return true;
            }

            public function end(?string $content = null): bool
            {
                return true;
            }
        };
        $server = $this->createStub(Server::class);
        $server->method('stats')->willReturn(['connection_num' => 1]);

        return (new MetricsHandler($server))->handle($request, $response) ? $response->code : null;
    }
}
