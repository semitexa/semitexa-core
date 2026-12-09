<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/** Which of a tool's arguments a caller may set. */
enum ToolArgumentPolicy: string
{
    /** None: the tool takes no input. */
    case None = 'none';
    /** Only the ones #[AsTool] names in exposeArguments. */
    case Allowlisted = 'allowlisted';
    /** Every option of the console command. */
    case All = 'all';
}
