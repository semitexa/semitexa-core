<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\Request;
use Semitexa\Core\Server\SwooleBootstrap;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Tests\Support\StaticState;
use Semitexa\Core\Tests\Support\ThrowingLogger;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

final class SwooleBootstrapTest extends TestCase
{
    /** The site's own image switches proc_open() off (disable_functions), and Swoole's DNS functions and its mail() start a helper by it. */
    #[Test]
    public function without_proc_open_a_dns_question_is_answered_and_the_start_says_nothing(): void
    {
        $script = tempnam(sys_get_temp_dir(), 'semitexa-hooks-');
        self::assertIsString($script);
        file_put_contents($script, sprintf(<<<'PHP'
            <?php
            require %s;
            $hooks = (new \ReflectionMethod(\Semitexa\Core\Server\SwooleBootstrap::class, 'hooks'))->invoke(null, function_exists('proc_open'));
            \Swoole\Runtime::enableCoroutine($hooks);
            \Swoole\Coroutine\run(static function (): void {
                try {
                    echo gettype(checkdnsrr('localhost', 'A')), "\n";
                } catch (\Throwable $e) {
                    echo $e::class, ': ', $e->getMessage(), "\n";
                }
            });
            echo ($hooks & SWOOLE_HOOK_TCP) !== 0 && ($hooks & SWOOLE_HOOK_SLEEP) !== 0 ? 'the others are hooked' : 'too few hooks', "\n";
            PHP, var_export(dirname((string) (new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2) . '/autoload.php', true)));
        try {
            exec('php -d disable_functions=proc_open ' . escapeshellarg($script) . ' 2>&1', $said, $exit);
        } finally {
            unlink($script);
        }

        self::assertSame([0, ['boolean', 'the others are hooked']], [$exit, $said]);
        $all = (new \ReflectionMethod(SwooleBootstrap::class, 'hooks'))->invoke(null, true);
        self::assertSame(SWOOLE_HOOK_ALL, $all, 'with proc_open() nothing changes');
    }

    /** Whatever a handler before the app throws is answered and logged; uncaught it ended the worker. */
    #[Test]
    public function an_error_before_the_app_is_a_plain_500_unless_the_answer_is_over(): void
    {
        $log = new class implements LoggerInterface {
            /** @var list<array{string, mixed}> */
            public array $said = [];

            public function error(string $message, array $context = []): void
            {
                $this->said[] = [$message, $context['message'] ?? null];
            }

            public function critical(string $message, array $context = []): void
            {
            }

            public function warning(string $message, array $context = []): void
            {
            }

            public function info(string $message, array $context = []): void
            {
            }

            public function notice(string $message, array $context = []): void
            {
            }

            public function debug(string $message, array $context = []): void
            {
            }
        };
        $before = StaticState::snapshot(StaticLoggerBridge::class);
        StaticLoggerBridge::set($log);
        try {
            $open = $this->responseSpy(writable: true);
            SwooleBootstrap::answerUncaught(new \TypeError('must be of type string'), new SwooleRequest(), $open);
            $over = $this->responseSpy(writable: false);
            SwooleBootstrap::answerUncaught(new \TypeError('too late'), new SwooleRequest(), $over);
        } finally {
            StaticState::restore($before);
        }

        self::assertSame([500, 'Internal Server Error'], [$open->statusCode, $open->body]);
        self::assertSame([null, null], [$over->statusCode, $over->body]);
        self::assertSame([['A request failed before the app', 'must be of type string'], ['A request failed before the app', 'too late']], $log->said);
    }

    #[Test]
    public function an_error_before_the_app_is_answered_even_when_logging_it_fails(): void
    {
        $response = $this->responseSpy(writable: true);
        ThrowingLogger::during(static fn () => SwooleBootstrap::answerUncaught(new \TypeError('x'), new SwooleRequest(), $response));

        self::assertSame([500, 'Internal Server Error'], [$response->statusCode, $response->body]);
    }

    /** @return SwooleResponse&object{statusCode: ?int, body: ?string} */
    private function responseSpy(bool $writable): SwooleResponse
    {
        return new class ($writable) extends SwooleResponse {
            public ?int $statusCode = null;
            public ?string $body = null;

            public function __construct(private readonly bool $writable)
            {
            }

            public function isWritable(): bool
            {
                return $this->writable;
            }

            public function header($key, $value, $format = true): bool
            {
                return true;
            }

            public function status($http_code, $reason = ''): bool
            {
                $this->statusCode = is_int($http_code) ? $http_code : null;

                return true;
            }

            public function end($content = null): bool
            {
                $this->body = is_string($content) ? $content : null;

                return true;
            }
        };
    }

    #[Test]
    public function bootstrap_fatal_error_returns_html_for_browser_requests(): void
    {
        $response = SwooleBootstrap::buildFatalErrorResponse(
            new \RuntimeException('Boot failed'),
            $this->makeEnvironment(debug: false),
            $this->makeHtmlRequest('/boom'),
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaders()['Content-Type']);
        self::assertStringContainsString('500 Internal Server Error', $response->getContent());
    }

    #[Test]
    public function bootstrap_fatal_error_uses_application_error_route_when_available(): void
    {
        $app = new class extends Application {
            public function __construct()
            {
            }

            public function renderErrorThrowable(\Throwable $throwable, Request $request, ?array $currentRoute = null): ?HttpResponse
            {
                if ($request->getPath() === '/__unreachable-null') {
                    return null;
                }

                return HttpResponse::html('<h1>custom fatal</h1>', 500);
            }
        };

        $response = SwooleBootstrap::buildFatalErrorResponse(
            new \RuntimeException('Boot failed'),
            $this->makeEnvironment(debug: false),
            $this->makeHtmlRequest('/boom'),
            $app,
        );

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('custom fatal', $response->getContent());
    }

    #[Test]
    public function emit_response_headers_preserves_set_cookie_and_joins_other_multi_value_headers(): void
    {
        $response = new TestSwooleResponse();

        $method = new \ReflectionMethod(SwooleBootstrap::class, 'emitResponseHeaders');
        $method->setAccessible(true);
        $method->invoke(
            null,
            [
                'Set-Cookie' => ['first=1; Path=/', 'second=2; Path=/'],
                'Vary' => ['Accept', 'Accept-Encoding'],
                'Content-Type' => 'text/html; charset=utf-8',
            ],
            $response->headerEmitter(),
        );

        self::assertSame(
            [
                ['Set-Cookie', ['first=1; Path=/', 'second=2; Path=/']],
                ['Vary', ['Accept', 'Accept-Encoding']],
                ['Content-Type', 'text/html; charset=utf-8'],
            ],
            $response->headers,
        );
    }

    private function makeHtmlRequest(string $uri): Request
    {
        return new Request(
            method: 'GET',
            uri: $uri,
            headers: ['Accept' => 'text/html'],
            query: [],
            post: [],
            server: [],
            cookies: [],
        );
    }

    private function makeEnvironment(bool $debug = false): Environment
    {
        return new Environment(
            appEnv: $debug ? 'dev' : 'prod',
            appDebug: $debug,
            appName: 'Semitexa Test',
            appHost: 'localhost',
            appPort: 8000,
            swoolePort: 9501,
            swooleSsePort: 9503,
            swooleHost: '127.0.0.1',
            swooleWorkerNum: 1,
            swooleMaxRequest: 1000,
            swooleMaxCoroutine: 1000,
            swooleLogFile: 'var/log/swoole.log',
            swooleLogLevel: 1,
            swooleSessionTableSize: 1024,
            swooleSessionMaxBytes: 65535,
            swooleSseWorkerTableSize: 1024,
            swooleSseDeliverTableSize: 1024,
            swooleSsePayloadMaxBytes: 65535,
            corsAllowOrigin: '*',
            corsAllowMethods: 'GET, POST',
            corsAllowHeaders: 'Content-Type',
            corsAllowCredentials: false,
        );
    }
}

final class TestSwooleResponse
{
    /** @var list<array{0: string, 1: mixed}> */
    public array $headers = [];

    public function headerEmitter(): \Closure
    {
        return function (string $name, mixed $value): void {
            $this->headers[] = [$name, $value];
        };
    }
}
