<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Pipeline;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Http\Response\ResponseFormat;
use Semitexa\Core\Pipeline\ResponseRenderer;
use Semitexa\Core\Request;

/**
 * The documented JSON endpoint (docs routing/adding-routes, GET /status): a
 * resource with #[AsResource(format: ResponseFormat::Json)] that fills its
 * render context. Its auto-derived handle made Accept: application/json answer
 * a page document, {"page":…,"content":{…"data":{"message":…}}}, while
 * Accept: * / * answered {"message":…} as documented (core 2026.12.01.0453;
 * tk-json-resource-answers-page-document-to-accept-json).
 */
final class JsonResourceIsNotAPageTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function accepts(): array
    {
        return [
            'application/json' => ['application/json'],
            'any'              => ['*/*'],
            'a browser'        => ['text/html,application/xhtml+xml,*/*;q=0.8'],
        ];
    }

    #[Test]
    #[DataProvider('accepts')]
    public function a_json_resource_answers_its_own_context_whatever_the_client_accepts(string $accept): void
    {
        $rendered = (new ResponseRenderer())->render($this->statusResource(), null, $this->get($accept), $this->route());

        self::assertTrue(method_exists($rendered, 'getContent'));
        self::assertSame(['message' => 'Hello from the Website module'], json_decode((string) $rendered->getContent(), true));
    }

    private function statusResource(): object
    {
        return new class {
            private string $content = '';
            /** @var array<string, mixed> */
            private array $context = ['message' => 'Hello from the Website module'];

            public function getRenderHandle(): string
            {
                return 'website.status';
            }

            public function getRenderFormat(): ResponseFormat
            {
                return ResponseFormat::Json;
            }

            /** @return array<string, mixed> */
            public function getRenderContext(): array
            {
                return $this->context;
            }

            /** @param array<string, mixed> $context */
            public function setRenderContext(array $context): void
            {
                $this->context = $context;
            }

            public function getContent(): string
            {
                return $this->content;
            }

            public function setContent(string $content): void
            {
                $this->content = $content;
            }

            public function setHeader(string $name, string $value): void
            {
            }
        };
    }

    private function route(): DiscoveredRoute
    {
        return new DiscoveredRoute(
            path: '/status',
            methods: ['GET'],
            name: 'status',
            requestClass: 'Stub\\StatusPayload',
            responseClass: 'Stub\\StatusResource',
            handlers: [],
            type: 'http_request',
            transport: null,
            produces: null,
            consumes: null,
            module: 'Website',
        );
    }

    private function get(string $accept): Request
    {
        return new Request(
            method: 'GET',
            uri: '/status',
            headers: ['Accept' => $accept],
            query: [],
            post: [],
            server: ['request_uri' => '/status'],
            cookies: [],
        );
    }
}
