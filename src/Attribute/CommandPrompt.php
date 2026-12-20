<?php

declare(strict_types=1);

namespace Semitexa\Core\Attribute;

use Attribute;

/**
 * On a property of an #[AsCommand] Payload DTO: the value is asked on the terminal, never taken
 * from the command line, where it would stay in the shell's history and the process list (a
 * password). Hidden by default: what is typed is not echoed, and the terminal's echo and the
 * process's signal handlers are given back however the read ends. A hidden one needs stty and the
 * pcntl and posix extensions (so not Windows); without them it is refused as an input error
 * naming the field. With no terminal it is never asked: a required field then refuses the run,
 * one with a default keeps it.
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class CommandPrompt
{
    public function __construct(
        public readonly string $question,
        public readonly bool $hidden = true,
    ) {
    }
}
