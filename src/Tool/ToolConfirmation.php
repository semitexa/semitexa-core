<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/** When a person must say yes before a tool runs. A policy of the host, not part of MCP. */
enum ToolConfirmation: string
{
    case Never = 'never';
    case Always = 'always';
    /** Only a call that changes something: a tool marked readOnly runs without asking. */
    case WhenMutating = 'when_mutating';
}
