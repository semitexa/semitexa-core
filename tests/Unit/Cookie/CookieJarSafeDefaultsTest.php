<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Cookie;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Cookie\CookieJar;
use Semitexa\Core\Request;

/**
 * CookieJar::set() is safe by default and refuses what a browser would drop
 * (tk-cookie-jar-safe-defaults-and-unknown-options,
 * tk-cookie-jar-refuses-cookies-browsers-drop).
 */
final class CookieJarSafeDefaultsTest extends TestCase
{
    private string|false $secureSetting;

    protected function setUp(): void
    {
        $this->secureSetting = getenv('SESSION_COOKIE_SECURE');
        putenv('SESSION_COOKIE_SECURE=auto');
    }

    protected function tearDown(): void
    {
        putenv($this->secureSetting === false ? 'SESSION_COOKIE_SECURE' : 'SESSION_COOKIE_SECURE=' . $this->secureSetting);
    }

    #[Test]
    public function a_cookie_is_http_only_and_same_site_lax_unless_the_caller_says_otherwise(): void
    {
        $jar = self::jar();
        $jar->set('cart', 'k1');
        $jar->set('XSRF-TOKEN', 'abc', ['httpOnly' => false, 'sameSite' => 'strict']);

        [$cart, $xsrf] = $jar->getSetCookieLines();
        self::assertSame('cart=k1; Path=/; HttpOnly; SameSite=Lax', $cart);
        self::assertSame('XSRF-TOKEN=abc; Path=/; SameSite=strict', $xsrf);
    }

    #[Test]
    public function secure_follows_the_request_and_the_setting(): void
    {
        $https = self::jar('https');
        $https->set('a', '1');
        self::assertSame('a=1; Path=/; Secure; HttpOnly; SameSite=Lax', $https->getSetCookieLines()[0]);

        $http = self::jar('http');
        $http->set('a', '1');
        self::assertSame('a=1; Path=/; HttpOnly; SameSite=Lax', $http->getSetCookieLines()[0]);

        putenv('SESSION_COOKIE_SECURE=always');
        $forced = self::jar('http');
        $forced->set('a', '1');
        self::assertSame('a=1; Path=/; Secure; HttpOnly; SameSite=Lax', $forced->getSetCookieLines()[0]);

        $https->set('b', '2', ['secure' => false]);
        self::assertSame('b=2; Path=/; HttpOnly; SameSite=Lax', $https->getSetCookieLines()[1]);
    }

    #[Test]
    public function a_misspelled_option_is_refused_with_the_accepted_keys(): void
    {
        foreach (['httponly', 'samesite', 'max_age'] as $key) {
            try {
                self::jar()->set('a', '1', [$key => true]);
                self::fail("'{$key}' was accepted.");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString("unknown option '{$key}'", $e->getMessage());
                self::assertStringContainsString('httpOnly, sameSite', $e->getMessage());
            }
        }
    }

    #[Test]
    public function a_cookie_over_4096_bytes_is_refused(): void
    {
        $cart = json_encode(array_fill(0, 400, ['sku' => 'SKU-000123', 'qty' => 2, 'note' => 'gift wrap']), JSON_THROW_ON_ERROR);
        self::assertGreaterThan(15000, strlen($cart));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/Cookie 'cart' is \\d+ bytes encoded, over the 4096/");
        self::jar('https')->set('cart', $cart);
    }

    #[Test]
    public function the_limit_is_4096_bytes_of_name_and_value_without_the_separator(): void
    {
        $jar = self::jar();
        $jar->set('a', str_repeat('x', 4095));
        self::assertStringStartsWith('a=' . str_repeat('x', 4095) . ';', $jar->getSetCookieLines()[0]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Cookie 'a' is 4097 bytes encoded");
        $jar->set('a', str_repeat('x', 4096));
    }

    #[Test]
    public function same_site_none_without_secure_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("SameSite=None without Secure");
        self::jar('http')->set('embed', '1', ['sameSite' => 'None']);
    }

    #[Test]
    public function same_site_none_with_secure_is_sent(): void
    {
        $jar = self::jar('http');
        $jar->set('embed', '1', ['sameSite' => 'None', 'secure' => true]);

        self::assertSame('embed=1; Path=/; Secure; HttpOnly; SameSite=None', $jar->getSetCookieLines()[0]);
    }

    #[Test]
    public function an_unknown_same_site_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("SameSite 'lax-ish' is not lax, strict or none");
        self::jar()->set('a', '1', ['sameSite' => 'lax-ish']);
    }

    #[Test]
    public function remove_sends_the_same_expiring_line_as_before(): void
    {
        $jar = self::jar('https');
        $jar->remove('locale', '/', 'example.com');

        self::assertMatchesRegularExpression('/^locale=; Expires=[^;]+; Max-Age=0; Path=\/; Domain=example\.com$/', $jar->getSetCookieLines()[0]);
    }

    private static function jar(string $scheme = 'http'): CookieJar
    {
        return new CookieJar(new Request(
            method: 'GET',
            uri: '/',
            headers: ['Host' => 'example.com'],
            query: [],
            post: [],
            server: ['HTTPS' => $scheme === 'https' ? 'on' : 'off', 'REQUEST_SCHEME' => $scheme, 'SERVER_PORT' => $scheme === 'https' ? '443' : '80'],
            cookies: [],
        ));
    }
}
