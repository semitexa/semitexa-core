<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * A tool that is not a console command: a class with `#[AsTool(name: ...)]`
 * and no `#[AsCommand]` runs through this method.
 */
interface ToolInterface
{
    /**
     * Run the tool. A failure the caller should read is a ToolResult::error();
     * a throw is a failure of the tool itself.
     *
     * @param array<string, mixed> $arguments only the arguments the tool's policy lets a caller set,
     *        shaped by its input schema
     */
    public function call(array $arguments, ToolCall $call): ToolResult;
}
