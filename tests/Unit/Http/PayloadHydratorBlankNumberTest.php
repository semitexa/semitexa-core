<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Exception\TypeMismatchException;
use Semitexa\Core\Http\PayloadHydrator;
use Semitexa\Core\Request;
use Semitexa\Core\Tests\Unit\Http\Fixtures\HydratorQuantityFixturePayload;

/**
 * A blank or null number under a non-nullable int or float is a 422 naming
 * the field, in every mode, as ' ' and 'abc' already were. It became 0: a
 * form whose quantity was left empty ordered zero items, one whose price was
 * cleared paid zero (idea-hydrator-blank-number-is-a-422).
 */
final class PayloadHydratorBlankNumberTest extends TestCase
{
    /** @return iterable<string, array{Request, string}> */
    public static function blankNumbers(): iterable
    {
        foreach ([false, true] as $strict) {
            $mode = $strict ? 'strict' : 'lenient';
            yield "an empty form quantity, {$mode}" => [self::form(['qty' => ''], $strict), 'qty'];
            yield "an empty form price, {$mode}" => [self::form(['price' => ''], $strict), 'price'];
            yield "a JSON null quantity, {$mode}" => [self::json('{"qty":null}', $strict), 'qty'];
            yield "a JSON empty price, {$mode}" => [self::json('{"price":""}', $strict), 'price'];
        }
    }

    #[Test]
    #[DataProvider('blankNumbers')]
    public function a_blank_number_is_refused_naming_its_field(Request $request, string $field): void
    {
        try {
            PayloadHydrator::hydrate(new HydratorQuantityFixturePayload(), $request);
            self::fail("a blank {$field} reached its setter");
        } catch (TypeMismatchException $refused) {
            self::assertSame($field, $refused->field);
        }
    }

    #[Test]
    public function an_absent_number_keeps_its_default(): void
    {
        $payload = new HydratorQuantityFixturePayload();

        PayloadHydrator::hydrate($payload, self::form(['agree' => '1'], false));

        self::assertSame(1, $payload->qty);
        self::assertSame(9.5, $payload->price);
    }

    #[Test]
    public function a_nullable_number_takes_blank_and_null_as_null(): void
    {
        $payload = new HydratorQuantityFixturePayload();
        PayloadHydrator::hydrate($payload, self::form(['note' => ''], false));
        self::assertNull($payload->note);

        $payload = new HydratorQuantityFixturePayload();
        PayloadHydrator::hydrate($payload, self::json('{"note":null}', true));
        self::assertNull($payload->note);
    }

    #[Test]
    public function an_empty_checkbox_is_false(): void
    {
        // Decided: a bool keeps checkbox semantics; an empty value is unticked.
        $payload = new HydratorQuantityFixturePayload();

        PayloadHydrator::hydrate($payload, self::form(['agree' => ''], false));

        self::assertFalse($payload->agree);
    }

    #[Test]
    public function a_number_that_is_given_is_hydrated(): void
    {
        $payload = new HydratorQuantityFixturePayload();

        PayloadHydrator::hydrate($payload, self::form(['qty' => '3', 'price' => '0'], false));

        self::assertSame(3, $payload->qty);
        self::assertSame(0.0, $payload->price);
    }

    /** @param array<string, string> $fields */
    private static function form(array $fields, bool $strict): Request
    {
        return new Request(
            method: 'POST',
            uri: '/order',
            headers: ['Content-Type' => 'application/x-www-form-urlencoded'],
            query: [],
            post: $fields,
            server: [],
            cookies: [],
            content: http_build_query($fields),
            strictHydration: $strict,
        );
    }

    private static function json(string $body, bool $strict): Request
    {
        return new Request(
            method: 'POST',
            uri: '/order',
            headers: ['Content-Type' => 'application/json'],
            query: [],
            post: [],
            server: [],
            cookies: [],
            content: $body,
            strictHydration: $strict,
        );
    }
}
