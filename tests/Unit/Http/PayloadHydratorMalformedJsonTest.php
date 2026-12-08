<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Exception\MalformedRequestBodyException;
use Semitexa\Core\Http\HttpStatus;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\Pipeline\PayloadAdmission;
use Semitexa\Core\Request;
use Semitexa\Core\RequestFactory;
use Semitexa\Core\Tests\Unit\Http\Fixtures\HydratorTextFixturePayload;

/**
 * A JSON body that does not decode to an object used to leave the payload on
 * its defaults, and the handler ran on them. It is a 400 naming the decode
 * error now, before any setter runs.
 */
final class PayloadHydratorMalformedJsonTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function malformed(): iterable
    {
        yield 'a syntax error' => ['{"name":', 'Syntax error'];
        yield 'nesting past the limit' => ['{"name":' . str_repeat('[', 70) . str_repeat(']', 70) . '}', 'nested deeper than 64 levels'];
        // The object and 64 arrays: 65 containers.
        yield 'one level past the limit' => ['{"tags":' . str_repeat('[', 64) . str_repeat(']', 64) . '}', 'nested deeper than 64 levels'];
        yield 'a raw control character' => ["{\"name\":\"a\x01b\"}", 'Control character error'];
        yield 'a string, not an object' => ['"Taras"', 'it is string'];
        yield 'a list, not an object' => ['["a","b"]', 'it is array'];
        yield 'a number, not an object' => ['42', 'it is int'];
        yield 'a NUL, which is not JSON whitespace' => ["\x00", 'Control character error'];
        yield 'a vertical tab, which is not JSON whitespace' => ["\x0B", 'Control character error'];
    }

    #[Test]
    #[DataProvider('malformed')]
    public function it_is_a_400_naming_the_decode_error_and_no_setter_runs(string $body, string $named): void
    {
        $payload = new HydratorTextFixturePayload();
        $payload->name = 'untouched';

        try {
            PayloadHydrator::hydrate($payload, self::json($body));
            self::fail('the handler would have run on the defaults');
        } catch (MalformedRequestBodyException $refused) {
            self::assertSame(HttpStatus::BadRequest, $refused->getStatusCode());
            self::assertStringContainsString($named, $refused->getMessage());
        }
        self::assertSame('untouched', $payload->name, 'no setter ran');
    }

    #[Test]
    public function the_admission_answers_it_as_the_400_not_a_422(): void
    {
        $admission = (new \ReflectionClass(PayloadAdmission::class))->newInstanceWithoutConstructor();

        $result = (new \ReflectionMethod(PayloadAdmission::class, 'fillAndValidatePayload'))
            ->invoke($admission, new HydratorTextFixturePayload(), self::json('{"name":'));

        self::assertIsArray($result);
        self::assertInstanceOf(MalformedRequestBodyException::class, $result[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyOrObject(): iterable
    {
        yield 'an empty body' => [''];
        yield 'whitespace only' => ["  \n"];
        yield 'an empty object' => ['{}'];
        yield 'an object with only numeric keys' => ['{"0":"a"}'];
    }

    #[Test]
    #[DataProvider('emptyOrObject')]
    public function an_empty_body_or_object_keeps_the_defaults(string $body): void
    {
        $payload = new HydratorTextFixturePayload();
        $payload->name = 'default';

        PayloadHydrator::hydrate($payload, self::json($body));

        self::assertSame('default', $payload->name);
    }

    #[Test]
    public function sixty_four_levels_are_accepted(): void
    {
        $payload = new HydratorTextFixturePayload();

        // The object and 63 arrays: 64 containers, the stated limit.
        PayloadHydrator::hydrate($payload, self::json('{"tags":' . str_repeat('[', 63) . '1' . str_repeat(']', 63) . '}'));

        self::assertCount(1, $payload->tags);
    }

    #[Test]
    public function a_blank_json_body_does_not_read_the_post_data(): void
    {
        $payload = new HydratorTextFixturePayload();
        $payload->name = 'default';

        PayloadHydrator::hydrate($payload, RequestFactory::fromArray([
            'method' => 'POST',
            'uri' => '/x',
            'headers' => ['Content-Type' => 'application/json'],
            'content' => "  \n",
            'post' => ['name' => 'override'],
        ]));

        self::assertSame('default', $payload->name);
    }

    #[Test]
    public function a_valid_object_still_hydrates(): void
    {
        $payload = new HydratorTextFixturePayload();

        PayloadHydrator::hydrate($payload, self::json('{"name":"Taras","tags":["a"]}'));

        self::assertSame('Taras', $payload->name);
        self::assertSame(['a'], $payload->tags);
    }

    private static function json(string $body): Request
    {
        return RequestFactory::fromArray([
            'method' => 'POST',
            'uri' => '/x',
            'headers' => ['Content-Type' => 'application/json'],
            'content' => $body,
        ]);
    }
}
