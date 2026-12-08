<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Exception\TypeMismatchException;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\RequestFactory;
use Semitexa\Core\Tests\Unit\Http\Fixtures\HydratorNumberFixturePayload;

/**
 * A JSON number under a string setter arrives as the client wrote it. A
 * 20-digit id was decoded as a float and reached the setter as
 * "1.2345678901235E+19"; 123456789012.345 reached it as "123456789012.35".
 */
final class PayloadHydratorJsonNumberTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function keptAsWritten(): iterable
    {
        yield 'an id past PHP_INT_MAX' => ['{"ext_id":12345678901234567890}', 'extId', '12345678901234567890'];
        yield 'an amount of 15 digits' => ['{"amount":123456789012.345}', 'amount', '123456789012.345'];
        yield 'a short fraction' => ['{"amount":0.10}', 'amount', '0.1'];
        yield 'a whole float, as (string) gave it' => ['{"amount":1000.0}', 'amount', '1000'];
        yield 'a plain integer' => ['{"amount":42}', 'amount', '42'];
        yield 'a small number kept exactly' => ['{"amount":0.000030517578125}', 'amount', '0.000030517578125'];
        yield 'a small negative one' => ['{"amount":-1.5e-7}', 'amount', '-0.00000015'];
    }

    #[Test]
    #[DataProvider('keptAsWritten')]
    public function a_json_number_reaches_a_string_setter_unrounded(string $body, string $property, string $expected): void
    {
        $payload = new HydratorNumberFixturePayload();

        PayloadHydrator::hydrate($payload, self::jsonRequest($body));

        self::assertSame($expected, $payload->{$property});
    }

    #[Test]
    public function a_number_that_lost_digits_on_the_way_in_is_refused(): void
    {
        try {
            PayloadHydrator::hydrate(new HydratorNumberFixturePayload(), self::jsonRequest('{"amount":123456789012345678.25}'));
            self::fail('a rounded amount reached the setter');
        } catch (TypeMismatchException $refused) {
            self::assertSame('amount', $refused->field);
            self::assertStringContainsString('in quotes', $refused->getMessage(), 'it says how to send the value');
        }
    }

    #[Test]
    public function an_int_setter_still_refuses_an_id_past_php_int_max(): void
    {
        try {
            PayloadHydrator::hydrate(new HydratorNumberFixturePayload(), self::jsonRequest('{"count":12345678901234567890}'));
            self::fail('a clamped id reached the int setter');
        } catch (TypeMismatchException $refused) {
            self::assertSame('count', $refused->field);
        }
    }

    #[Test]
    public function an_int_setter_takes_an_int(): void
    {
        $payload = new HydratorNumberFixturePayload();

        PayloadHydrator::hydrate($payload, self::jsonRequest('{"count":9007199254740993}'));

        self::assertSame(9007199254740993, $payload->count);
    }

    private static function jsonRequest(string $body): \Semitexa\Core\Request
    {
        return RequestFactory::fromArray([
            'method' => 'POST',
            'uri' => '/x',
            'headers' => ['Content-Type' => 'application/json'],
            'content' => $body,
        ]);
    }
}
