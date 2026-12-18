<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * An #[AsCommand] Payload DTO the console cannot read: a field type it has no input for, an
 * attribute on a field with no setter, a list argument that is not the last. The message names
 * the class, the field and the fix.
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
final class InvalidPayloadCommandException extends \LogicException
{
}
