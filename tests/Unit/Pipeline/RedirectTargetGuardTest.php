<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Pipeline;

use Semitexa\Core\Tests\Support\StaticState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Pipeline\ResponseRenderer;
use Semitexa\Core\Request;
use Semitexa\Locale\Context\LocaleContextStore;

/**
 * The open-redirect guard (VULN-006) decides on parse_url()'s reading of the
 * target, but the browser decides where it goes — and a browser reads `\` as `/`
 * and drops TAB/CR/LF, so a target parse_url() sees as a local path can still
 * name another host.
 */
final class RedirectTargetGuardTest extends TestCase
{
    /** @var array{class: class-string, values: array<string, mixed>} */
    private array $localeState;

    protected function setUp(): void
    {
        // Snapshot BEFORE resetting: whatever an earlier test left in the
        // store is put back in tearDown(), so this class leaves no trace.
        $this->localeState = StaticState::snapshot(LocaleContextStore::class);
        LocaleContextStore::clearFallback();
        LocaleContextStore::setUrlPrefixEnabled(false);
    }

    protected function tearDown(): void
    {
        StaticState::restore($this->localeState);
    }

    /** @return iterable<string, array{string}> */
    public static function offSiteTargets(): iterable
    {
        yield 'slash backslash' => ['/\\evil.com/'];
        yield 'double backslash' => ['\\\\evil.com/'];
        yield 'backslash slash' => ['\\/evil.com/'];
        yield 'slash tab slash' => ["/\t/evil.com/"];
        yield 'slash newline slash' => ["/\n/evil.com/"];
        yield 'slash carriage return slash' => ["/\r/evil.com/"];
        yield 'leading space scheme relative' => [' //evil.com/'];
        yield 'scheme without authority slashes' => ['https:/evil.com/'];
        yield 'scheme with no slashes' => ['http:evil.com'];
        // PHP reads site.test as the host of these; a browser reads `\` as `/`
        // and goes to evil.example.
        yield 'absolute backslash userinfo' => ['https://evil.example\\@site.test/path'];
        yield 'scheme relative backslash userinfo' => ['//evil.example\\@site.test/path'];
        yield 'absolute with tab in authority' => ["https://evil.example\t@site.test/path"];
        yield 'javascript scheme' => ['javascript:alert(1)'];
    }

    #[Test]
    #[DataProvider('offSiteTargets')]
    public function a_target_a_browser_reads_as_another_host_falls_back_to_root(string $target): void
    {
        self::assertSame('/', $this->location($target));
    }

    /** @return iterable<string, array{string, string}> */
    public static function acceptedTargets(): iterable
    {
        yield 'root relative path' => ['/app/properties', '/app/properties'];
        yield 'root relative with query' => ['/app?err=input', '/app?err=input'];
        yield 'root' => ['/', '/'];
        yield 'query only' => ['?q=1', '?q=1'];
        yield 'fragment only' => ['#top', '#top'];
        yield 'path relative' => ['page', 'page'];
        yield 'same host absolute' => ['https://site.test/app', 'https://site.test/app'];
        yield 'allowed oauth provider' => ['https://accounts.google.com/o/oauth2/auth', 'https://accounts.google.com/o/oauth2/auth'];
        yield 'foreign absolute' => ['https://evil.com/', '/'];
    }

    #[Test]
    #[DataProvider('acceptedTargets')]
    public function legitimate_targets_keep_their_existing_treatment(string $target, string $expected): void
    {
        self::assertSame($expected, $this->location($target));
    }

    /** @return iterable<string, array{string}> */
    public static function otherSites(): iterable
    {
        yield 'a provider nobody here has heard of' => ['https://gitlab.example/oauth/authorize?state=a%2Fb&scope=openid%20email#x'];
        yield 'with a port' => ['https://gitlab.example:8443/oauth/authorize'];
        yield 'plain http that stays on the machine' => ['http://gitlab.localhost:3000/oauth/authorize'];
        yield 'plain http to a development name' => ['http://gitlab.test/oauth/authorize'];
        yield 'a server known by its address' => ['https://[2001:db8::1]:8443/oauth/authorize'];
        yield 'the same of four numbers' => ['https://192.0.2.17/oauth/authorize'];
        yield 'a name that ends in a digit' => ['https://gitlab.example.k8s2/oauth/authorize'];
        yield 'a name of another alphabet, as DNS has it' => ['https://xn--80ak6aa92e.example/'];
    }

    #[Test]
    #[DataProvider('otherSites')]
    public function another_site_the_code_names_is_reached_as_it_is(string $target): void
    {
        LocaleContextStore::setUrlPrefixEnabled(true);
        LocaleContextStore::setDefaultLocale('en');
        LocaleContextStore::setLocale('uk');

        self::assertSame($target, $this->locationOf((new ResourceResponse())->setExternalRedirect($target)));
    }

    /** @return iterable<string, array{string}> */
    public static function noAddressOfAnotherSite(): iterable
    {
        yield from self::offSiteTargets();
        yield 'a path' => ['/oauth/authorize'];
        yield 'nothing' => [''];
        yield 'scheme relative' => ['//gitlab.example/oauth/authorize'];
        yield 'brackets around what is no address' => ['https://[not-ipv6]/authorize'];
        yield 'brackets that do not end' => ['https://[::1/authorize'];
        yield 'a name that is none' => ['https://gitlab..example/authorize'];
        yield 'a name with a percent' => ['https://gitlab%2eexample/authorize'];
        yield 'a name with a hyphen at its end' => ['https://gitlab-.example/authorize'];
        yield 'this machine, as one number' => ['https://2130706433/'];
        yield 'this machine, as two in two ways' => ['https://0x7f.1/'];
        yield 'this machine, as four in eights' => ['https://0177.0.0.1/'];
        yield 'an address with a dot after it' => ['https://192.0.2.17./'];
        yield 'a name that ends in a number, which no browser opens' => ['https://gitlab.256/'];
        yield 'plain http to another machine' => ['http://gitlab.example/oauth/authorize'];
        yield 'plain http to a host named like a local one' => ['http://localhost.evil.example/'];
        yield 'credentials' => ['https://gitlab.example@evil.example/'];
        yield 'a password' => ['https://a:b@evil.example/'];
        yield 'three slashes, which a browser skips' => ['https:///evil.example/'];
        yield 'a header after it' => ["https://gitlab.example/\r\nSet-Cookie: a=b"];
    }

    #[Test]
    #[DataProvider('noAddressOfAnotherSite')]
    public function what_is_no_address_of_another_site_is_refused_at_once(string $target): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ResourceResponse())->setExternalRedirect($target);
    }

    /** The later call decides: what was said of one target is not true of the next. */
    #[Test]
    public function a_plain_redirect_after_an_external_one_is_guarded_again(): void
    {
        $resource = (new ResourceResponse())->setExternalRedirect('https://gitlab.example/')->setRedirect('https://evil.example/');

        self::assertFalse($resource->isRedirectExternal());
        self::assertSame('/', $this->locationOf($resource));
    }

    private function location(string $target): string
    {
        return $this->locationOf((new ResourceResponse())->setRedirect($target));
    }

    private function locationOf(ResourceResponse $resource): string
    {
        $request = new Request(
            method: 'POST',
            uri: '/login',
            headers: ['Host' => 'site.test'],
            query: [],
            post: [],
            server: ['request_uri' => '/login'],
            cookies: [],
        );
        $route = new DiscoveredRoute(
            path: '/login',
            methods: ['POST'],
            name: 'login',
            requestClass: 'Stub\\Payload',
            responseClass: null,
            handlers: [],
            type: 'http_request',
            transport: null,
            produces: null,
            consumes: null,
            module: 'stub',
        );

        $response = (new ResponseRenderer())->render($resource, null, $request, $route);

        self::assertInstanceOf(HttpResponse::class, $response);
        $location = $response->getHeaders()['Location'] ?? null;
        self::assertIsString($location);

        return $location;
    }
}
