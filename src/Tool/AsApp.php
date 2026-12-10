<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use Attribute;
use Semitexa\Core\Config\EnvValueResolver;

/**
 * An app: a window the shell opens on its entry route, and that the assistant
 * may offer to open. Not a tool: an app runs nothing, so it has no surfaces,
 * hints, arguments or confirmation, and it is never listed to an MCP client.
 * semitexa/llm reads it into the assistant's manifest; semitexa/os opens it.
 *
 * A class is a tool or an app, never both.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AsApp
{
    public readonly bool $resolvedAllowed;

    public function __construct(
        /** The app's name, unique among apps and tools (Notes, Calendar). */
        public string $name,
        /** A short name for people, shown in launchers. */
        public string $title,
        /** The route whose GET response renders inside the window (/os/app/notes). */
        public string $entry,
        /** A Lucide icon name or a glyph. */
        public string $icon = '',
        public ?string $summary = null,
        public ?string $useWhen = null,
        public ?string $avoidWhen = null,
        /** For the server operator only: left out of every tenant's launcher and manifest. */
        public bool $operatorOnly = false,
        /** Off when false. A string is resolved as an env value (`env::X::true`). */
        public bool|string $allowed = true,
    ) {
        if (trim($name) === '' || trim($title) === '' || trim($entry) === '') {
            throw new \ValueError('AsApp needs a name, a title and an entry route.');
        }
        $this->resolvedAllowed = self::resolveAllowed($allowed);
    }

    private static function resolveAllowed(bool|string $allowed): bool
    {
        if (is_bool($allowed)) {
            return $allowed;
        }
        $resolved = EnvValueResolver::resolve($allowed);
        $resolved = is_scalar($resolved) ? (string) $resolved : '';

        return match (strtolower(trim($resolved))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off', '' => false,
            default => throw new \ValueError(sprintf('AsApp allowed must resolve to a boolean-like value, got "%s".', $resolved)),
        };
    }
}
