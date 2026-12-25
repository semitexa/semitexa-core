<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\ClientIp;
use Semitexa\Core\Http\ThisMachine;
use Semitexa\Core\Request;
use Semitexa\Core\RequestFactory;
use Swoole\Http\Request as SwooleRequest;

/**
 * tk-request-loses-a-header-sent-twice: Swoole gives a header that came in several lines as an array, and
 * the request had none of it. A proxy that adds a line of its own to the visitor's was seen by nobody.
 */
final class RequestHeadersTest extends TestCase
{
    private const NAMES = ['TRUSTED_PROXIES', 'SEMITEXA_DEV_SURFACES'];

    /** @var array<string, string|false> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::NAMES as $name) {
            $this->before[$name] = getenv($name);
        }
        putenv('TRUSTED_PROXIES=127.0.0.1');
        putenv('SEMITEXA_DEV_SURFACES=');
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    #[Test]
    public function a_header_that_came_in_several_lines_is_one_list_of_them(): void
    {
        $lines = ['accept' => ['text/html', 'application/json;q=0.5'], 'x-one' => 'as it is', 'x-count' => 3];
        $list = ['accept' => 'text/html, application/json;q=0.5', 'x-one' => 'as it is', 'x-count' => '3'];

        self::assertSame($list, $this->request($lines)->headers);
        self::assertSame($list, RequestFactory::fromArray(['headers' => $lines])->headers);
        self::assertSame([], $this->request(null)->headers);
        self::assertSame([], RequestFactory::headers(null));
    }

    /** @return iterable<string, array{array<string, string|list<string>>, string, bool}> */
    public static function visitors(): iterable
    {
        yield 'at this machine' => [[], '127.0.0.1', true];
        yield 'through a proxy' => [['x-forwarded-for' => '203.0.113.9'], '203.0.113.9', false];
        yield 'with a line of their own' => [['x-forwarded-for' => ['127.0.0.1', '203.0.113.9']], '203.0.113.9', false];
        yield 'with an empty line of their own' => [['x-forwarded-for' => ['', '203.0.113.9']], '203.0.113.9', false];
        yield 'through a proxy that names nobody, twice' => [['x-forwarded-for' => ['', '']], '127.0.0.1', false];
        yield 'through two proxies here' => [['x-forwarded-for' => ['198.51.100.7, 203.0.113.9', '127.0.0.1']], '203.0.113.9', false];
    }

    /** @param array<string, string|list<string>> $lines */
    #[Test]
    #[DataProvider('visitors')]
    public function who_is_asking_is_what_the_proxy_s_own_line_says(array $lines, string $address, bool $here): void
    {
        $request = $this->request(['host' => 'localhost'] + $lines);

        self::assertSame($address, ClientIp::of($request));
        self::assertSame($here, ThisMachine::sent($request));
    }

    private function request(mixed $header): Request
    {
        $swoole = new class extends SwooleRequest {
            public function getContent(): string|false
            {
                return false;
            }
        };
        $swoole->header = $header;
        $swoole->server = ['request_method' => 'GET', 'request_uri' => '/', 'remote_addr' => '127.0.0.1'];

        return RequestFactory::fromSwoole($swoole);
    }
}
