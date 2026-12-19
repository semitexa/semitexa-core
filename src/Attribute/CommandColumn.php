<?php

declare(strict_types=1);

namespace Semitexa\Core\Attribute;

use Attribute;

/**
 * On a public property of a row a console command returns in its table: the property is a
 * column, in declaration order, headed by $header (by default the property name in words:
 * createdAt -> "Created at"). Only marked properties are shown, so a row object that also
 * carries a secret (a password hash) never prints it by being returned.
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class CommandColumn
{
    public function __construct(
        public readonly ?string $header = null,
    ) {
    }
}
