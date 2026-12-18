<?php

declare(strict_types=1);

namespace Semitexa\Core\Attribute;

use Attribute;

/**
 * On a property of an #[AsCommand] Payload DTO: the field is a positional argument, in the
 * order the properties are declared. Every other field with a public setter is an --option.
 * An array field takes the rest of the words, so it must be the last argument.
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class CommandArgument
{
    public function __construct(
        public readonly string $description = '',
    ) {
    }
}
