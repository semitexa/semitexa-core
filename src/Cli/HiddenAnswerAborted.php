<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Symfony\Component\Console\Exception\RuntimeException;

/**
 * A hidden read that ended without an answer because the person ended it: the input closed
 * (Ctrl-D) or an interrupt came. The prompter then asks nothing more in this run, as Symfony stops
 * asking once its input has ended (review, core#333).
 *
 * Not yet @api: part of the console-on-payload proof (step S9 decides).
 */
final class HiddenAnswerAborted extends RuntimeException
{
}
