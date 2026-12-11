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
        $errors = $this->validator()->run(array_fill(0, 200_000, 'x'));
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
    public function a_small_error_list_is_left_as_it_is(): void
    {
        $errors = ['name' => ['This value should not be blank.'], 'email' => ['This value is not a valid email address.']];

        self::assertSame($errors, (new PayloadValidationException($errors))->getErrors());
    }

    private function validator(): object
    {
        return new class {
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
    }
}
