<?php

declare(strict_types=1);

namespace Semitexa\Core\Attribute;

use Attribute;

/**
 * On a property of an #[AsCommand] Payload DTO: what its --option says in the help, and an
 * optional one-letter shortcut. A field needs it only for those: every field with a public
 * setter is an option already, named after the field in kebab case (dryRun -> --dry-run).
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class CommandOption
{
    public function __construct(
        public readonly string $description = '',
        public readonly ?string $shortcut = null,
    ) {
    }
}
