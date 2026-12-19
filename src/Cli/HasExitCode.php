<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * What a console command returns when it ends without an exception but not with 0: the exit
 * code the console process ends with. A failure is an exception (a refused input 2, anything
 * else 1); this is for the answers that are neither ("nothing to do" as 3, a diff found as 1).
 *
 * Not yet @api: part of the console-on-payload proof, promised only once the operator decides
 * on it (tk-console-payload-contract-design, step S9).
 */
interface HasExitCode
{
    /** @return int<0, 255> */
    public function exitCode(): int;
}
