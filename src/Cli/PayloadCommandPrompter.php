<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * Asks for a #[CommandPrompt] field. The console has one only on a terminal; without it a
 * prompt is never read from anywhere else (tk-console-payload-contract-design, step S2).
 *
 * Not yet @api: part of the console-on-payload proof (step S9 decides).
 */
interface PayloadCommandPrompter
{
    /** The answer as typed; '' when none was given. */
    public function ask(PayloadCommandField $field): string;
}
