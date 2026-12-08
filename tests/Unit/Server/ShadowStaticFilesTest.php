<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\ShadowResponses;
use Semitexa\Core\Server\ShadowStaticFiles;
use Swoole\Http\Request as SwooleRequest;
use Swoole\Http\Response as SwooleResponse;

/**
 * A shadow host's prebuilt files, as marena publishes landing sites: the
 * host's directory is a symlink to a built version, switched at runtime.
 */
final class ShadowStaticFilesTest extends TestCase
{
    private string $root;
    private string $sites;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/shadow-static-' . bin2hex(random_bytes(4));
        $this->root = $base . '/public';
        $this->sites = $base . '/sites';
        foreach (['/v1/uk', '/v2'] as $dir) {
            mkdir($this->sites . $dir, 0775, true);
        }
        mkdir($this->root, 0775, true);
        file_put_contents($this->sites . '/v1/index.html', '<h1>one</h1>');
        file_put_contents($this->sites . '/v1/uk/index.html', '<h1>uk</h1>');
        file_put_contents($this->sites . '/v1/ab12.css', 'body{}');
        file_put_contents($this->sites . '/v1/.env', 'SECRET=1');
        file_put_contents($this->sites . '/v1/404.html', '<p>our own 404</p>');
        file_put_contents($this->sites . '/v2/index.html', '<h1>two</h1>');
        file_put_contents($base . '/outside.html', 'outside');
        symlink('../../outside.html', $this->sites . '/v1/escape.html');
        file_put_contents($this->sites . '/v1/page.bin', '<h1>linked</h1>');
        symlink('page.bin', $this->sites . '/v1/linked.html');
        symlink('../sites/v1', $this->root . '/shop.example');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg(dirname($this->root)));
    }

    #[Test]
    public function the_hosts_files_are_served_with_index_pages_and_types(): void
    {
        $home = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/');
        self::assertSame(200, $home['status'] ?? null);
        self::assertSame('<h1>one</h1>', file_get_contents((string) ($home['file'] ?? '')));
        self::assertSame('text/html; charset=utf-8', $home['headers']['Content-Type'] ?? null);
        self::assertIsArray($home);
        self::assertArrayHasKey('ETag', $home['headers']);
        self::assertArrayNotHasKey('Cache-Control', $home['headers'], 'HTML takes SHADOW_CACHE_CONTROL');

        $css = ShadowStaticFiles::find($this->root, 'shop.example', 'HEAD', '/ab12.css?v=3');
        self::assertSame('text/css; charset=utf-8', $css['headers']['Content-Type'] ?? null);
        self::assertSame('public, max-age=3600', $css['headers']['Cache-Control'] ?? null);

        self::assertSame('<h1>uk</h1>', file_get_contents((string) (ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/uk/')['file'] ?? '')));
        self::assertSame(
            ['status' => 301, 'headers' => ['Location' => '/uk/?a=1'], 'file' => null],
            ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/uk?a=1'),
        );
    }

    #[Test]
    public function nothing_outside_the_hosts_directory_and_no_dot_file_is_served(): void
    {
        self::assertSame(200, ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/index.html')['status'] ?? null);
        // The escape link points at a file that exists: refused for leaving, not for dangling.
        self::assertSame('outside', file_get_contents($this->sites . '/v1/escape.html'));
        foreach (['/../outside.html', '/%2e%2e/outside.html', '/uk/../../outside.html', '/.env', '/escape.html', '/uk//index.html', "/index.html%00", '/..%5coutside.html'] as $path) {
            self::assertNull(ShadowStaticFiles::find($this->root, 'shop.example', 'GET', $path), $path);
        }
        self::assertNull(ShadowStaticFiles::find($this->root, 'other.example', 'GET', '/'), 'a host with no directory');
        self::assertNull(ShadowStaticFiles::find($this->root, '', 'GET', '/'), 'no host');
    }

    #[Test]
    public function a_linked_file_takes_the_type_of_the_name_asked_for(): void
    {
        $linked = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/linked.html');

        self::assertSame('<h1>linked</h1>', file_get_contents((string) ($linked['file'] ?? '')));
        self::assertSame('text/html; charset=utf-8', $linked['headers']['Content-Type'] ?? null);
    }

    #[Test]
    public function only_get_and_head_and_only_existing_files_answer(): void
    {
        self::assertSame(200, ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/')['status'] ?? null);
        self::assertNull(ShadowStaticFiles::find($this->root, 'shop.example', 'POST', '/'), 'a form POST goes on to the routes');
        self::assertNull(ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/lp-intake/abc'));
    }

    #[Test]
    public function switching_the_hosts_symlink_serves_the_new_version_at_once(): void
    {
        self::assertSame('<h1>one</h1>', file_get_contents((string) (ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/')['file'] ?? '')));

        // Switched by another process (the publisher), as PHP's own unlink()
        // would clear its realpath cache: a stale one served the old version.
        $link = escapeshellarg($this->root . '/shop.example');
        exec('ln -sfn ../sites/v2 ' . $link);
        self::assertSame('<h1>two</h1>', file_get_contents((string) (ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/')['file'] ?? '')));

        exec('rm ' . $link);
        self::assertNull(ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/'), 'unpublished');

        // A link further down: host -> current -> v1, then current -> v2.
        exec('ln -sfn v1 ' . escapeshellarg($this->sites . '/current') . ' && ln -sfn ../sites/current ' . $link);
        self::assertSame('<h1>one</h1>', file_get_contents((string) (ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/')['file'] ?? '')));
        exec('ln -sfn v2 ' . escapeshellarg($this->sites . '/current'));
        self::assertSame('<h1>two</h1>', file_get_contents((string) (ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/')['file'] ?? '')));
    }

    #[Test]
    public function a_matching_etag_is_a_304(): void
    {
        // Two versions with an equal page, mtime and size: their tags differ.
        file_put_contents($this->sites . '/v2/same.css', 'x{}');
        file_put_contents($this->sites . '/v1/same.css', 'x{}');
        touch($this->sites . '/v1/same.css', 1_700_000_000);
        touch($this->sites . '/v2/same.css', 1_700_000_000);
        $v1 = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/same.css')['headers']['ETag'] ?? '';
        self::assertMatchesRegularExpression('~^W/"[0-9a-f]{20}"$~', $v1);
        exec('ln -sfn ../sites/v2 ' . escapeshellarg($this->root . '/shop.example'));
        $v2 = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/same.css', $v1);
        self::assertSame(200, $v2['status'] ?? null, "v1's tag does not keep v2's file away");
        self::assertMatchesRegularExpression('~^W/"[0-9a-f]{20}"$~', $v2['headers']['ETag'] ?? '');
        self::assertNotSame($v1, $v2['headers']['ETag'] ?? $v1);
        exec('ln -sfn ../sites/v1 ' . escapeshellarg($this->root . '/shop.example'));

        // Replaced by a rename at the same path, equal content, size and mtime.
        $before = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/same.css')['headers']['ETag'] ?? '';
        self::assertMatchesRegularExpression('~^W/"[0-9a-f]{20}"$~', $before);
        file_put_contents($this->sites . '/v1/same.new', 'y{}');
        touch($this->sites . '/v1/same.new', 1_700_000_000);
        rename($this->sites . '/v1/same.new', $this->sites . '/v1/same.css');
        $renamed = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/same.css', $before);
        self::assertSame(200, $renamed['status'] ?? null, 'a renamed-in file is not the old one');
        self::assertMatchesRegularExpression('~^W/"[0-9a-f]{20}"$~', $renamed['headers']['ETag'] ?? '');
        self::assertNotSame($before, $renamed['headers']['ETag'] ?? $before);

        $etag = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/ab12.css')['headers']['ETag'] ?? '';
        self::assertStringStartsWith('W/"', $etag);

        $again = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/ab12.css', 'W/"0-0", ' . substr($etag, 2));
        self::assertSame(304, $again['status'] ?? null);
        self::assertIsArray($again);
        self::assertArrayHasKey('file', $again);
        self::assertNull($again['file']);
        self::assertSame(200, ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/ab12.css', 'W/"0-0"')['status'] ?? null);
    }

    #[Test]
    public function under_a_star_an_unlisted_host_gets_its_own_error_page_uncached(): void
    {
        $env = ['SHADOW_HOSTS' => getenv('SHADOW_HOSTS'), 'SHADOW_ERROR_PAGES' => getenv('SHADOW_ERROR_PAGES')];
        $pages = new \ReflectionProperty(ShadowResponses::class, 'pages');
        $cached = $pages->getValue();
        putenv('SHADOW_HOSTS=*');
        putenv('SHADOW_ERROR_PAGES=' . $this->root);
        try {
            $before = count((array) $pages->getValue());
            self::assertSame('<p>our own 404</p>', ShadowResponses::status(404, 'shop.example')->getContent());
            self::assertStringContainsString('<h1>Not Found</h1>', ShadowResponses::status(404, 'other.example')->getContent());
            self::assertNotEmpty((array) $pages->getValue());
            self::assertLessThanOrEqual($before + 1, count((array) $pages->getValue()), 'only the shared page is kept');
        } finally {
            $pages->setValue(null, $cached);
            foreach ($env as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    #[Test]
    public function a_304_and_a_301_carry_no_default_type_and_a_304_the_files_size(): void
    {
        $previous = getenv('SHADOW_STATIC_ROOT');
        putenv('SHADOW_STATIC_ROOT=' . $this->root);
        try {
            $etag = ShadowStaticFiles::find($this->root, 'shop.example', 'GET', '/ab12.css')['headers']['ETag'] ?? '';
            self::assertStringStartsWith('W/"', $etag);

            $notModified = $this->spy();
            self::assertTrue(ShadowStaticFiles::serve($this->request('/ab12.css', $etag), $notModified, 'shop.example'));
            self::assertSame(304, $notModified->statusCode);
            self::assertSame('', $notModified->headersSet['Content-Type'] ?? null, 'Swoole\'s text/html default is dropped');
            self::assertSame('6', $notModified->headersSet['Content-Length'] ?? null, "the 200's size, not Swoole's 0");
            $order = array_keys($notModified->headersSet);
            self::assertContains('Content-Encoding', $order);
            self::assertSame('', $notModified->headersSet['Content-Encoding'], 'compression off, or Swoole drops the length');
            self::assertLessThan(array_search('Content-Length', $order, true), array_search('Content-Encoding', $order, true));

            $moved = $this->spy();
            self::assertTrue(ShadowStaticFiles::serve($this->request('/uk'), $moved, 'shop.example'));
            self::assertSame(301, $moved->statusCode);
            self::assertSame('/uk/', $moved->headersSet['Location'] ?? null);
            self::assertSame('', $moved->headersSet['Content-Type'] ?? null);
        } finally {
            putenv($previous === false ? 'SHADOW_STATIC_ROOT' : 'SHADOW_STATIC_ROOT=' . $previous);
        }
    }

    private function request(string $uri, ?string $ifNoneMatch = null): SwooleRequest
    {
        $request = new SwooleRequest();
        $request->server = ['request_method' => 'GET', 'request_uri' => $uri];
        $request->header = $ifNoneMatch === null ? [] : ['if-none-match' => $ifNoneMatch];

        return $request;
    }

    /** @return SwooleResponse&object{headersSet: array<string, mixed>, statusCode: ?int} */
    private function spy(): SwooleResponse
    {
        return new class extends SwooleResponse {
            /** @var array<string, mixed> */
            public array $headersSet = [];
            public ?int $statusCode = null;

            public function header($key, $value, $format = true): bool
            {
                $this->headersSet[is_string($key) ? $key : ''] = $value;

                return true;
            }

            public function status($http_code, $reason = ''): bool
            {
                $this->statusCode = is_int($http_code) ? $http_code : null;

                return true;
            }

            public function end($content = null): bool
            {
                return true;
            }
        };
    }
}
