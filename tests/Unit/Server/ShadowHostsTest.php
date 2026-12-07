<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Server\ShadowHosts;
use Semitexa\Core\Server\ShadowResponses;

final class ShadowHostsTest extends TestCase
{
    #[Test]
    public function a_listed_host_matches_whatever_its_case_port_or_trailing_dot(): void
    {
        $hosts = new ShadowHosts(['Marena.example', ' www.marena.example ']);

        self::assertSame('marena.example', $hosts->match('MARENA.example:443'));
        self::assertSame('marena.example', $hosts->match('marena.example.'));
        self::assertSame('www.marena.example', $hosts->match('www.marena.example'));
        self::assertNull($hosts->match('console.example'));
        self::assertNull($hosts->match(null));
    }

    #[Test]
    public function every_host_but_the_excepted_ones_is_in_shadow_under_a_star(): void
    {
        $hosts = new ShadowHosts(['*'], ['console.example']);

        self::assertSame('203.0.113.5', $hosts->match('203.0.113.5:9502'), 'a scanner on the bare IP');
        self::assertSame('', $hosts->match(null), 'a request with no Host');
        self::assertNull($hosts->match('Console.example:8080'));
    }

    #[Test]
    public function nothing_is_in_shadow_when_nothing_is_listed(): void
    {
        $hosts = new ShadowHosts(['', ' ']);

        self::assertTrue($hosts->isEmpty());
        self::assertNull($hosts->match('anything.example'));
    }

    #[Test]
    public function the_scrub_drops_framework_headers_and_cookies_and_keeps_the_apps(): void
    {
        $scrubbed = ShadowResponses::scrub(new HttpResponse('body', 200, [
            'Server' => 'swoole-http-server',
            'Server-Timing' => 'sx-process;desc="12"',
            'X-Semitexa-Trace' => 'abc',
            'Allow' => 'GET, OPTIONS',
            'Vary' => ['X-Semitexa-Shell, Accept', 'Accept-Encoding'],
            'Set-Cookie' => ['semitexa_session=1; Path=/', 'XSRF-TOKEN=2; Path=/', 'locale=uk; Path=/', 'basket=3; Path=/'],
            'Content-Type' => 'text/html',
        ]));

        self::assertSame([
            'Vary' => 'Accept, Accept-Encoding',
            'Set-Cookie' => ['basket=3; Path=/'],
            'Content-Type' => 'text/html',
        ], $scrubbed->getHeaders());
        self::assertSame('body', $scrubbed->getContent());
    }
}
