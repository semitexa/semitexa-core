<?php

declare(strict_types=1);

namespace Semitexa\Core\Limit;

use Attribute;

/**
 * Declares a usage metric the class records per account, once per metric, on
 * the app, tool or handler that counts it. `bin/semitexa limits:keys` lists
 * every declared metric beside the limit keys, so a product knows what it can
 * read and bill without reading the code.
 *
 *     #[AsUsageMetric('notes.created', summary: 'Notes an account created.')]
 *
 * A metric is named like a limit key ({@see AsLimitKey::isValidKey()}); one
 * name can be both, the thing limited and the thing counted.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class AsUsageMetric
{
    public function __construct(
        public string $metric,
        /** What one unit of it is. */
        public string $summary = '',
    ) {
        if (!AsLimitKey::isValidKey($metric)) {
            throw new \ValueError("A usage metric is lowercase words joined by dots, dashes or underscores, such as 'notes.created'; got '{$metric}'.");
        }
    }
}
