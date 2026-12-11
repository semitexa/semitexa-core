<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Pipeline;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\DiscoveredRoute;
use Semitexa\Core\Pipeline\JsonBody;
use Semitexa\Core\Pipeline\ResponseRenderer;
use Semitexa\Core\Request;
use Semitexa\Core\Resource\RenderProfile;

/**
 * A page asked for JSON whose context holds invalid UTF-8 or NAN answered 200
 * with an empty body: json_encode() said false and the renderer sent ''. It
 * throws now, so the pipeline answers a reported 500 naming the bad key.
 */
final class UnencodableJsonContextIsReportedTest extends TestCase
{
    #[Test]
    public function invalid_utf8_in_the_context_is_refused_with_its_key(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage("at key 'product.name'");

        (new ResponseRenderer())->render($this->page(['product' => ['id' => 1, 'name' => "caf\xC3"]]), null, $this->get(), $this->route());
    }

    #[Test]
    public function nan_in_the_context_is_refused_with_its_key(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage("at key 'stats.0'");

        (new ResponseRenderer())->render($this->page(['stats' => [NAN]]), null, $this->get(), $this->route());
    }

    #[Test]
    public function a_clean_context_still_answers_its_json(): void
    {
        $rendered = (new ResponseRenderer())->render($this->page(['name' => 'café']), null, $this->get(), $this->route());

        self::assertTrue(method_exists($rendered, 'getContent'));
        self::assertSame('{"name":"café"}', $rendered->getContent());
    }

    #[Test]
    public function the_encoder_names_the_value_itself_as_no_key(): void
    {
        $this->expectExceptionMessage('The response body cannot be encoded as JSON: ');

        JsonBody::encode(INF);
    }

    /** @param array<string, mixed> $context */
    private function page(array $context): object
    {
        return new class ($context) {
            private string $content = '';

            /** @var array<string, string> */
            private array $headers = [];

            /** @param array<string, mixed> $context */
            public function __construct(private readonly array $context)
            {
            }

            public function getRenderHandle(): string
            {
                return 'feed.page';
            }

            /** @return array<string, mixed> */
            public function getRenderContext(): array
            {
                return $this->context;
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
                $this->headers[$name] = $value;
            }

            /** @return array<string, string> */
            public function getHeaders(): array
            {
                return $this->headers;
            }
        };
    }

    private function route(): DiscoveredRoute
    {
        return new DiscoveredRoute(
            path: '/feed',
            methods: ['GET'],
            name: 'feed',
            requestClass: 'Stub\\Payload',
            responseClass: 'Stub\\Response',
            handlers: [],
            type: 'http_request',
            transport: null,
            produces: null,
            consumes: null,
            module: 'stub',
            renderProfile: RenderProfile::Json,
        );
    }

    private function get(): Request
    {
        return new Request(
            method: 'GET',
            uri: '/feed',
            headers: ['Accept' => 'application/json'],
            query: [],
            post: [],
            server: ['request_uri' => '/feed'],
            cookies: [],
        );
    }
}
