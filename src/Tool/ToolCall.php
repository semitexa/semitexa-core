<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * Who calls a tool, from where, and how: what a tool may need beyond its
 * arguments. New fields come with defaults, so a tool never has to change
 * its signature for them.
 */
final readonly class ToolCall
{
    public function __construct(
        /** The surface the call came through: web, console, telegram, mcp, or a project's own. */
        public string $surface,
        /** Say what would change, change nothing. Only a tool that declares supportsDryRun is called so. */
        public bool $dryRun = false,
        /** The person or credential acting, when the surface knows one. */
        public ?string $actorId = null,
        public ?string $tenantId = null,
    ) {}
}
