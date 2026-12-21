<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use Attribute;
use Semitexa\Core\Config\EnvValueResolver;

/**
 * An app: a window the shell opens on its entry route, and that the assistant
 * may offer to open. Not a tool: an app runs nothing, so it has no surfaces,
 * hints or confirmation, and it is never listed to an MCP client. It may take
 * launch arguments: what to open it at (a page's name, a folder), which the
 * shell hands to its entry route.
 * semitexa/llm reads it into the assistant's manifest; semitexa/os opens it.
 *
 * A class is a tool or an app, never both.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AsApp
{
    public readonly bool $resolvedAllowed;

    /**
     * @param list<string> $exposeArguments launch arguments the assistant may set (lowercase words)
     * @param array<string, string> $argumentHints argument => one line saying what goes in it; every
     *        key is one of $exposeArguments
     */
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
        public array $exposeArguments = [],
        public array $argumentHints = [],
        /** Who it is for: the site's staff (the default), or its members too. */
        public ToolAudience $audience = ToolAudience::Staff,
        /**
         * An app nobody may be shut out of, Settings first: a site's state for it is never read,
         * so it is neither turned off nor restricted there ({@see AppAccessRule}).
         */
        public bool $essential = false,
    ) {
        if (trim($name) === '' || trim($title) === '' || trim($entry) === '') {
            throw new \ValueError('AsApp needs a name, a title and an entry route.');
        }
        if ($operatorOnly && $audience === ToolAudience::Members) {
            throw new \ValueError(sprintf('AsApp %s is for the operator only and for members: it can be one of the two.', $name));
        }
        foreach ($exposeArguments as $argument) {
            if (preg_match('/^[a-z][a-z0-9_]*\z/', $argument) !== 1) {
                throw new \ValueError(sprintf('AsApp %s: launch argument "%s" is not a lowercase word.', $name, $argument));
            }
        }
        foreach (array_keys($argumentHints) as $argument) {
            if (!in_array($argument, $exposeArguments, true)) {
                throw new \ValueError(sprintf('AsApp %s: a hint for "%s", which is not one of its launch arguments.', $name, $argument));
            }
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
