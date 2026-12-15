<?php

declare(strict_types=1);

namespace Semitexa\Core\Limit;

use Attribute;

/**
 * Declares a limit key the class consults ({@see LimitsInterface}), once per
 * key, on the app, tool or handler that asks. `bin/semitexa limits:keys`
 * lists every declared key, so a product knows what it is able to limit.
 *
 *     #[AsLimitKey('notes.created', summary: 'Notes an account creates.')]
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AsLimitKey
{
    public function __construct(
        public string $key,
        /** What one unit of it is, for the product deciding on a limit. */
        public string $summary = '',
    ) {
        if (!self::isValidKey($key)) {
            throw new \ValueError("A limit key is lowercase words joined by dots, dashes or underscores, such as 'notes.created'; got '{$key}'.");
        }
    }

    public static function isValidKey(string $key): bool
    {
        return preg_match('/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/', $key) === 1 && strlen($key) <= 100;
    }
}
