<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Auth\Context\AuthContextStore;
use Semitexa\Core\Application;
use Semitexa\Core\Container\ContainerFactory;
use Semitexa\Core\Discovery\AttributeDiscovery;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Core\Request;
use Semitexa\Core\Server\ShadowResponses;
use Semitexa\Core\Tests\Fixtures\RateLimitDemo\Payload\LimitedPingPayload;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowDeniedPayload;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowElsewherePayload;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowForbiddenPayload;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowFormPayload;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowFailingPayload;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowLimitedPayload;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowPagePayload;
use Semitexa\Core\Tests\Support\FixtureModules;

/**
 * A shadow host through the real pipeline, as SwooleBootstrap serves it
 * (Application::handleShadowRequest, then ShadowResponses::scrub):
 * tk-shadow-host-gate.
 */
final class ShadowHostRuntimeTest extends TestCase
{
    private const HOST = 'marena.example';

    private const ENV = ['SHADOW_CACHE_CONTROL', 'SHADOW_ERROR_PAGES', 'SHADOW_HOSTS'];

    private Application $app;

    /** @var array<string, string|false> */
    private array $env = [];

    public static function setUpBeforeClass(): void
    {
        FixtureModules::install();
    }

    public static function tearDownAfterClass(): void
    {
        FixtureModules::uninstall();
    }

    protected function setUp(): void
    {
        $this->app = new Application();
        $container = ContainerFactory::get();
        $container->get(AttributeDiscovery::class)->initialize();
        $container->get(RateLimitStorage::class)->use(new InMemoryRateLimitStore());
        foreach (self::ENV as $name) {
            $this->env[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    #[Test]
    public function a_post_that_still_sends_a_session_cookie_reaches_its_handler(): void
    {
        // CodeRabbit, core#292: the CSRF check met the transient session and
        // answered 503 on every retry; a shadow host reads no session cookie.
        $answer = $this->shadow('POST', ShadowFormPayload::PATH, cookies: ['semitexa_session' => str_repeat('a', 64)]);

        self::assertSame(200, $answer->getStatusCode());
        self::assertSame('received', $answer->getContent());
    }

    #[Test]
    public function an_opted_in_route_answers_sessionless_with_no_framework_header(): void
    {
        $page = $this->shadow('GET', ShadowPagePayload::PATH, cookies: ['semitexa_session' => str_repeat('a', 64), 'XSRF-TOKEN' => 'x']);

        self::assertSame(200, $page->getStatusCode());
        self::assertSame('<p>the page</p>', $page->getContent());
        $headers = array_change_key_case($page->getHeaders(), CASE_LOWER);
        self::assertSame('text/html; charset=utf-8', $headers['content-type'] ?? null);
        self::assertArrayNotHasKey('x-semitexa-shell', $headers);
        self::assertArrayNotHasKey('set-cookie', $headers, 'no session cookie is set, nor a stale one expired');
        self::assertSame('Accept', $headers['vary'] ?? null);
    }

    #[Test]
    public function the_same_route_on_another_host_is_served_as_before(): void
    {
        $page = $this->app->handleRequest($this->request('GET', ShadowPagePayload::PATH, 'console.example'));
        $this->app->requestScopedContainer->reset();

        self::assertSame(200, $page->getStatusCode());
        self::assertSame('leak', array_change_key_case($page->getHeaders(), CASE_LOWER)['x-semitexa-shell'] ?? null);
    }

    #[Test]
    public function a_route_not_opted_in_and_an_unknown_path_get_the_same_plain_404(): void
    {
        $hidden = $this->shadow('GET', LimitedPingPayload::PATH);
        $unknown = $this->shadow('GET', '/wp-login.php');

        self::assertSame(404, $hidden->getStatusCode());
        self::assertSame(404, $unknown->getStatusCode());
        self::assertSame($unknown->getContent(), $hidden->getContent());
        self::assertSame($unknown->getHeaders(), $hidden->getHeaders());
        self::assertStringContainsString('<h1>Not Found</h1>', $unknown->getContent());
        self::assertStringNotContainsStringIgnoringCase('semitexa', $unknown->getContent());
    }

    #[Test]
    public function a_route_opted_in_for_another_shadow_host_is_not_found_here(): void
    {
        self::assertSame(404, $this->shadow('GET', ShadowElsewherePayload::PATH)->getStatusCode());
        self::assertSame('elsewhere', $this->shadow('GET', ShadowElsewherePayload::PATH, 'other.example')->getContent());
    }

    #[Test]
    public function options_and_a_wrong_method_are_a_404_with_no_allow(): void
    {
        foreach (['OPTIONS', 'POST', 'DELETE'] as $method) {
            $answer = $this->shadow($method, ShadowPagePayload::PATH);
            self::assertSame(404, $answer->getStatusCode(), $method);
            $headers = array_change_key_case($answer->getHeaders(), CASE_LOWER);
            self::assertSame('no-store', $headers['cache-control'] ?? null, $method);
            self::assertArrayNotHasKey('allow', $headers, $method);
        }
    }

    #[Test]
    public function a_failing_route_is_a_plain_500_that_tells_nothing(): void
    {
        $answer = $this->shadow('GET', ShadowFailingPayload::PATH);

        self::assertSame(500, $answer->getStatusCode());
        self::assertStringContainsString('<h1>Internal Server Error</h1>', $answer->getContent());
        self::assertStringNotContainsStringIgnoringCase('semitexa', $answer->getContent());
    }

    #[Test]
    public function an_auth_refusal_is_a_plain_401_or_403_and_no_error_route_runs(): void
    {
        // Fable, core#292: the 401 rendered the module's sign-in page (error.401)
        // and a 403 the framework's error card naming the method and path.
        $plain = $this->shadow('GET', '/wp-login.php')->getContent();
        foreach ([[ShadowDeniedPayload::PATH, 401, 'Unauthorized'], [ShadowForbiddenPayload::PATH, 403, 'Forbidden']] as [$path, $status, $reason]) {
            $answer = $this->shadow('GET', $path);
            self::assertSame($status, $answer->getStatusCode(), $path);
            self::assertSame(str_replace(['404 Not Found', 'Not Found'], [$status . ' ' . $reason, $reason], $plain), $answer->getContent(), $path);
        }
    }

    #[Test]
    public function a_rate_limited_route_is_a_plain_429_that_keeps_retry_after(): void
    {
        self::assertSame('fine', $this->shadow('GET', ShadowLimitedPayload::PATH)->getContent());
        $refused = $this->shadow('GET', ShadowLimitedPayload::PATH);

        self::assertSame(429, $refused->getStatusCode());
        self::assertStringContainsString('<h1>Too Many Requests</h1>', $refused->getContent());
        $headers = array_change_key_case($refused->getHeaders(), CASE_LOWER);
        self::assertGreaterThan(0, (int) ($headers['retry-after'] ?? 0));
        self::assertArrayNotHasKey('ratelimit-limit', $headers);
    }

    #[Test]
    public function the_app_brings_its_own_error_page_and_cache_control(): void
    {
        $dir = sys_get_temp_dir() . '/shadow-pages-' . bin2hex(random_bytes(4));
        mkdir($dir . '/pages.example', 0777, true);
        file_put_contents($dir . '/pages.example/404.html', '<p>our own 404</p>');
        $pages = new \ReflectionProperty(ShadowResponses::class, 'pages');
        $cached = $pages->getValue();
        putenv('SHADOW_ERROR_PAGES=' . $dir);
        // A page per host only for a host SHADOW_HOSTS names.
        putenv('SHADOW_HOSTS=pages.example');
        putenv('SHADOW_CACHE_CONTROL=public, max-age=300');
        try {
            self::assertSame('<p>our own 404</p>', $this->shadow('GET', '/nope', 'pages.example')->getContent());
            self::assertSame('public, max-age=300', array_change_key_case($this->shadow('GET', ShadowPagePayload::PATH)->getHeaders(), CASE_LOWER)['cache-control'] ?? null);
        } finally {
            $pages->setValue(null, $cached);
            unlink($dir . '/pages.example/404.html');
            rmdir($dir . '/pages.example');
            rmdir($dir);
        }
    }

    /** @param array<string, string> $cookies */
    private function shadow(string $method, string $path, string $host = self::HOST, array $cookies = []): HttpResponse
    {
        try {
            return ShadowResponses::scrub($this->app->handleShadowRequest($this->request($method, $path, $host, $cookies), $host));
        } finally {
            $this->app->requestScopedContainer->reset();
            AuthContextStore::clear();
        }
    }

    /** @param array<string, string> $cookies */
    private function request(string $method, string $path, string $host, array $cookies = []): Request
    {
        return new Request(
            method: $method,
            uri: $path,
            headers: ['Host' => $host, 'Accept' => 'text/html'],
            query: [],
            post: [],
            server: ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'remote_addr' => '203.0.113.20', 'HTTP_HOST' => $host],
            cookies: $cookies,
        );
    }
}
