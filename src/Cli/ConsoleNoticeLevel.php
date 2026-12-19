<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * How much a console notice matters. Its value is what --json says and what the text output
 * prefixes the notice with.
 *
 * Not yet @api: part of the console-on-payload proof (tk-console-payload-contract-design, S9).
 */
enum ConsoleNoticeLevel: string
{
    case Info = 'info';
    case Warning = 'warning';
    case Error = 'error';
}
