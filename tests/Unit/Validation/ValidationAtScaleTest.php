<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Validation;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Exception\PayloadValidationException;
use Semitexa\Core\Validation\Trait\CollectionValidationTrait;

/**
 * Validating many bad items is linear, and the 422 stays bounded.
 *
 * MEASURED 2026-12-11 before the fix: 16,000 bad list items took 0.92 s,
 * 32,000 took 3.9 s and 64,000 took 34 s. ValidatorCall copied the whole
 * error list for every item. A 200,000-item body would also have answered
 * with 200,000 fields.
 */
final class ValidationAtScaleTest extends TestCase
{
    #[Test]
    public function two_hundred_thousand_bad_items_validate_fast_and_answer_bounded(): void
    {
        $started = microtime(true);
        $errors = self::validateItems(array_fill(0, 200_000, 'x'));
        $invalid = new PayloadValidationException($errors);
        $elapsed = microtime(true) - $started;

        self::assertCount(200_000, $errors, 'every item was validated');
        self::assertLessThan(2.0, $elapsed);
        self::assertCount(PayloadValidationException::MAX_FIELDS, $invalid->getErrors());
        self::assertSame(['bad'], $invalid->getErrors()['items[0]'] ?? null, 'the first error stays');
        self::assertStringContainsString('199001 more were not reported', $invalid->getErrors()[PayloadValidationException::TRUNCATED_FIELD][0] ?? '');
    }

    #[Test]
    public function the_byte_limit_cuts_long_messages_but_keeps_the_first(): void
    {
        $long = str_repeat('m', 200_000);
        $invalid = new PayloadValidationException(['a' => [$long], 'b' => [$long], 'c' => ['short']]);

        self::assertSame(['a', PayloadValidationException::TRUNCATED_FIELD], array_keys($invalid->getErrors()));
    }

    #[Test]
    public function a_list_within_both_limits_is_left_as_it_is_whatever_serialize_says(): void
    {
        $errors = ['a' => [str_repeat('m', PayloadValidationException::MAX_BYTES - 1)]];

        self::assertSame($errors, (new PayloadValidationException($errors))->getErrors());
    }

    #[Test]
    public function numeric_field_names_are_measured_not_refused(): void
    {
        // The contract is field NAME => messages; PHP turns the names '0'..'1199'
        // into int keys at run time, which is the case this test exists for.
        /** @var array<string, list<string>> $errors */
        $errors = json_decode((string) json_encode(array_fill(0, 1_200, ['This value should not be blank.']), JSON_FORCE_OBJECT), true);

        $kept = (new PayloadValidationException($errors))->getErrors();

        self::assertCount(PayloadValidationException::MAX_FIELDS, $kept);
        self::assertSame(['This value should not be blank.'], $kept[array_key_first($kept)] ?? null);
    }

    #[Test]
    public function the_note_fits_inside_the_byte_limit(): void
    {
        $long = str_repeat('m', PayloadValidationException::MAX_BYTES - 200);
        $kept = (new PayloadValidationException(['a' => [$long], 'b' => [$long]]))->getErrors();

        $bytes = 0;
        foreach ($kept as $field => $messages) {
            $bytes += strlen((string) $field) + array_sum(array_map('strlen', $messages));
        }
        self::assertSame(['a', PayloadValidationException::TRUNCATED_FIELD], array_keys($kept));
        self::assertLessThanOrEqual(PayloadValidationException::MAX_BYTES, $bytes);
    }

    #[Test]
    public function a_first_error_too_long_for_the_note_is_cut_to_fit(): void
    {
        $long = str_repeat('m', 262_140);
        $kept = (new PayloadValidationException(['a' => [$long, 'second'], 'b' => [$long]]))->getErrors();

        $bytes = 0;
        foreach ($kept as $field => $messages) {
            $bytes += strlen((string) $field) + array_sum(array_map('strlen', $messages));
        }
        self::assertSame(['a', PayloadValidationException::TRUNCATED_FIELD], array_keys($kept));
        self::assertStringStartsWith('mmmm', $kept['a'][0] ?? '', 'the first error stays');
        self::assertLessThanOrEqual(PayloadValidationException::MAX_BYTES, $bytes);
    }

    #[Test]
    public function a_lone_oversized_error_says_it_was_cut_not_that_fields_were_dropped(): void
    {
        $kept = (new PayloadValidationException(['a' => [str_repeat('x', 300_000)]]))->getErrors();

        self::assertSame(['a', PayloadValidationException::TRUNCATED_FIELD], array_keys($kept));
        self::assertSame(
            ['Every failed field is reported. The first message was cut to fit the response limit.'],
            $kept[PayloadValidationException::TRUNCATED_FIELD] ?? null,
        );
    }

    #[Test]
    public function a_cut_first_message_stays_valid_utf8(): void
    {
        $long = str_repeat('я', 140_000);
        $kept = (new PayloadValidationException(['a' => [$long], 'b' => ['x']]))->getErrors();

        self::assertTrue(mb_check_encoding($kept['a'][0] ?? 'missing' . "\xff", 'UTF-8'));
        self::assertNotSame('', $kept['a'][0] ?? '');
    }

    #[Test]
    public function a_field_named_like_the_note_keeps_its_own_messages(): void
    {
        $errors = [PayloadValidationException::TRUNCATED_FIELD => ['bad']];
        for ($i = 0; $i < 1_000; $i++) {
            $errors["f$i"] = ['bad'];
        }

        $note = (new PayloadValidationException($errors))->getErrors()[PayloadValidationException::TRUNCATED_FIELD] ?? [];

        self::assertSame('bad', $note[0] ?? null);
        self::assertStringContainsString('after 999 failed fields; 2 more were not reported', $note[1] ?? '');
    }

    #[Test]
    public function a_small_error_list_is_left_as_it_is(): void
    {
        $errors = ['name' => ['This value should not be blank.'], 'email' => ['This value is not a valid email address.']];

        self::assertSame($errors, (new PayloadValidationException($errors))->getErrors());
    }

    /**
     * @param list<string> $items
     * @return array<string, list<string>>
     */
    private static function validateItems(array $items): array
    {
        $validator = new class {
            use CollectionValidationTrait;

            /**
             * @param list<string> $items
             * @return array<string, list<string>>
             */
            public function run(array $items): array
            {
                $errors = [];
                $this->validateListOf($errors, 'items', $items, static function (array &$e, string $path, mixed $v): void {
                    $e[$path][] = 'bad';
                });

                return $errors;
            }
        };

        return $validator->run($items);
    }
}
