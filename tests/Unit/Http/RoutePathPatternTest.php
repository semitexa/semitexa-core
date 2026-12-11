<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\Http\RoutePathPattern;
use Semitexa\Core\Request;

/**
 * Path parameters are read by name, not by group position.
 *
 * MEASURED 2026-12-04 (verify-R/route-hydrate.php): with the requirement
 * `locale => '(en|uk)'` on '/{locale}/posts/{id}', a request for /uk/posts/42
 * hydrated id = 'uk'. The requirement's own group took index 2, which was
 * read as the second placeholder.
 */
final class RoutePathPatternTest extends TestCase
{
    #[Test]
    public function a_requirement_with_its_own_group_does_not_shift_the_next_parameter(): void
    {
        $payload = PayloadHydrator::hydrate($this->postPayload(), $this->get('/uk/posts/42'));

        self::assertSame('uk', $payload->locale);
        self::assertSame('42', $payload->id);
    }

    #[Test]
    public function plain_requirements_still_bind_as_before(): void
    {
        $compiled = RoutePathPattern::compile('/{locale}/posts/{id}', ['locale' => 'en|uk', 'id' => '\d+']);

        self::assertSame(1, preg_match($compiled['regex'], '/en/posts/7', $m));
        self::assertSame(['locale' => 'en', 'id' => '7'], RoutePathPattern::values($compiled['groups'], $m));
        self::assertSame(0, preg_match($compiled['regex'], '/en/posts/abc'));
        self::assertSame(0, preg_match($compiled['regex'], '/de/posts/7'), 'an alternation stays inside its own group');
    }

    #[Test]
    public function the_router_and_the_hydrator_compile_the_same_regex(): void
    {
        $compiled = RoutePathPattern::compile('/{locale}/posts/{id}', ['locale' => '(en|uk)']);

        self::assertSame(1, preg_match($compiled['regex'], '/uk/posts/42', $m));
        self::assertSame(['locale' => 'uk', 'id' => '42'], RoutePathPattern::values($compiled['groups'], $m));
    }

    #[Test]
    public function literal_parts_of_the_path_are_matched_literally(): void
    {
        $compiled = RoutePathPattern::compile('/files/{name}.xml', []);

        self::assertSame(1, preg_match($compiled['regex'], '/files/a.xml'));
        self::assertSame(0, preg_match($compiled['regex'], '/files/aXxml'), 'the dot is a dot');
    }

    #[Test]
    public function a_requirement_naming_its_own_group_does_not_collide(): void
    {
        $compiled = RoutePathPattern::compile('/{locale}/posts/{id}', ['locale' => '(?P<p1>en|uk)']);

        self::assertSame(1, preg_match($compiled['regex'], '/uk/posts/42', $m));
        self::assertSame(['locale' => 'uk', 'id' => '42'], RoutePathPattern::values($compiled['groups'], $m));
    }

    #[Test]
    public function generated_names_stay_within_the_pcre_limit(): void
    {
        $requirement = '(?:p' . str_repeat('_', 40) . '|en|uk)';
        $compiled = RoutePathPattern::compile('/{locale}/posts/{id}', ['locale' => $requirement, 'id' => '(?<p0>\\d+)(?<p0_0>)']);

        self::assertSame(1, preg_match($compiled['regex'], '/uk/posts/42', $m));
        self::assertSame(['locale' => 'uk', 'id' => '42'], RoutePathPattern::values($compiled['groups'], $m));
        // p0 and p0_0 are taken, the long literal is not a group name: p1_.
        self::assertSame(['p1_0', 'p1_1'], array_keys($compiled['groups']));
    }

    #[Test]
    public function literal_text_that_looks_like_a_token_stays_literal(): void
    {
        $compiled = RoutePathPattern::compile('/__SEMITEXA_PLACEHOLDER_0__/{id}', []);

        self::assertSame(1, preg_match($compiled['regex'], '/__SEMITEXA_PLACEHOLDER_0__/42', $m));
        self::assertSame(['id' => '42'], RoutePathPattern::values($compiled['groups'], $m));
    }

    private function postPayload(): object
    {
        return new #[\Semitexa\Core\Attribute\AsPublicPayload(path: '/{locale}/posts/{id}', requirements: ['locale' => '(en|uk)'])] class {
            public ?string $locale = null;
            public ?string $id = null;

            public function setLocale(string $value): void
            {
                $this->locale = $value;
            }

            public function setId(string $value): void
            {
                $this->id = $value;
            }
        };
    }

    private function get(string $uri): Request
    {
        return new Request('GET', $uri, [], [], [], ['request_uri' => $uri], []);
    }
}
