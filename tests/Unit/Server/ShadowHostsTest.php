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
    public function under_a_star_a_host_that_is_not_a_plain_name_counts_as_none(): void
    {
        // Fable, core#292: '../other' reached the error-page file path.
        $hosts = new ShadowHosts(['*']);

        self::assertSame('', $hosts->match('../other'));
        self::assertSame('', $hosts->match('[/../../x]'));
        self::assertSame('', $hosts->match("a\x00b"));
        self::assertSame('[::1]', $hosts->match('[::1]:8080'));
        self::assertSame('shop-1.example', $hosts->match('shop-1.example'));
    }

    #[Test]
    public function error_pages_are_kept_per_listed_host_only(): void
    {
        $previous = getenv('SHADOW_HOSTS');
        putenv('SHADOW_HOSTS=*');
        $pages = new \ReflectionProperty(ShadowResponses::class, 'pages');
        $cached = $pages->getValue();
        try {
            ShadowResponses::status(404, 'first.example');
            $before = count((array) $pages->getValue());
            for ($i = 0; $i < 50; $i++) {
                ShadowResponses::status(404, 'h' . $i . '.example');
            }
            self::assertSame($before, count((array) $pages->getValue()), 'a client-chosen Host does not grow the cache');
        } finally {
            $pages->setValue(null, $cached);
            putenv($previous === false ? 'SHADOW_HOSTS' : 'SHADOW_HOSTS=' . $previous);
        }
    }

    #[Test]
    public function a_refusal_keeps_the_apps_cookies_and_retry_after(): void
    {
        $plain = ShadowResponses::neutralIfFramework(new HttpResponse('{"error":"x"}', 429, [
            'Retry-After' => '7',
            'Set-Cookie' => ['basket=3; Path=/'],
            'RateLimit-Limit' => '1',
        ]), 'x.example');

        self::assertSame(429, $plain->getStatusCode());
        self::assertStringContainsString('<h1>Too Many Requests</h1>', $plain->getContent());
        self::assertStringContainsString('<html lang="en">', $plain->getContent());
        self::assertSame('7', $plain->getHeaders()['Retry-After'] ?? null);
        self::assertSame(['basket=3; Path=/'], $plain->getHeaders()['Set-Cookie'] ?? null);
        self::assertArrayNotHasKey('RateLimit-Limit', $plain->getHeaders());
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
