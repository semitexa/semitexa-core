<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * Something a console command tells the person beside its answer: on a terminal it goes to
 * standard error, so the answer on standard output stays clean to pipe; under --json it is one
 * entry of "notices".
 *
 * Not yet @api: part of the console-on-payload proof (tk-console-payload-contract-design, S9).
 */
final class ConsoleNotice
{
    public function __construct(
        public readonly ConsoleNoticeLevel $level,
        public readonly string $message,
    ) {
    }
}
