<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use Attribute;
use Semitexa\Core\Config\EnvValueResolver;

/**
 * A tool an agent may call: a console command (with #[AsCommand]) or a class
 * implementing {@see ToolInterface} with a `name`.
 *
 * The words follow the Model Context Protocol. `title` and the hints are MCP's
 * own tool fields; `summary`, `useWhen` and `avoidWhen` make up its
 * description; the input schema comes from the command's options or from
 * `inputSchema`. The rest (`confirmation`, `supportsDryRun`, `operatorOnly`,
 * `allowed`, `surfaces`) is the host's policy, which MCP leaves to the host.
 *
 * The hints are pessimistic by default, as MCP's are: a tool that says nothing
 * may change things, may destroy them, gives a different result when called
 * twice and reaches outside the application. Say what is true of the tool.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class AsTool
{
    /**
     * The surfaces the framework knows. A project may name its own (an
     * assistant in its CRM, say); any lowercase word is accepted.
     */
    public const SURFACES = ['web', 'console', 'telegram', 'mcp'];

    public readonly bool $resolvedAllowed;

    public readonly ToolConfirmation $resolvedConfirmation;

    public readonly ToolArgumentPolicy $resolvedArgumentPolicy;

    /** @var list<string> */
    public readonly array $resolvedSurfaces;

    /** False when the tool is read-only: it destroys nothing. */
    public readonly bool $resolvedDestructive;

    /** True when the tool is read-only: reading twice changes nothing. */
    public readonly bool $resolvedIdempotent;

    /**
     * @param list<string> $exposeArguments the arguments a caller may set, under the Allowlisted policy
     * @param list<string> $requiredArguments
     * @param array<string, string> $argumentHints argument => one line saying what goes in it; a tool
     *        that is not a command has no option descriptions, so without a hint its input is bare
     * @param array<string, mixed>|null $inputSchema a JSON Schema object for a tool that is not a
     *        command; a command's schema comes from its options
     * @param list<string>|string $surfaces where the tool is offered: web, console, telegram, mcp, or a
     *        surface of the project's own (a lowercase word). A string is split on commas, so one env var can carry the list
     *        (`env::CMS_TOOL_SURFACES::console,web`)
     */
    public function __construct(
        /** The tool's name. A command takes its name from #[AsCommand]; any other tool must give one. */
        public ?string $name = null,
        /** A short name for people, shown in a client's list of tools. */
        public ?string $title = null,
        public ?string $summary = null,
        public ?string $useWhen = null,
        public ?string $avoidWhen = null,
        /** It changes nothing. */
        public bool $readOnly = false,
        /** It may delete or overwrite. Read only when readOnly is false. */
        public bool $destructive = true,
        /** A second call with the same arguments changes nothing more. Read only when readOnly is false. */
        public bool $idempotent = false,
        /** It reaches outside the application: the network, other systems, other people. */
        public bool $openWorld = true,
        public ToolConfirmation|string $confirmation = ToolConfirmation::Always,
        public bool $supportsDryRun = false,
        public ToolArgumentPolicy|string $argumentPolicy = ToolArgumentPolicy::Allowlisted,
        public array $exposeArguments = [],
        public array $requiredArguments = [],
        public array $argumentHints = [],
        public ?array $inputSchema = null,
        public array|string $surfaces = ['console'],
        /**
         * For the server operator only: left out of every tenant's list, for a
         * tool that reads across tenants (queues, the server's own state). A
         * request straight to the command is not stopped by this; it refuses
         * on its own.
         */
        public bool $operatorOnly = false,
        /** Off when false. A string is resolved as an env value (`env::X::true`). */
        public bool|string $allowed = true,
        /**
         * Who it is for: the site's staff (the default), or its members too.
         * A member who runs it runs it as themselves, never as the site.
         */
        public ToolAudience $audience = ToolAudience::Staff,
    ) {
        if ($operatorOnly && $audience === ToolAudience::Members) {
            throw new \ValueError(sprintf('#[AsTool] %s is for the operator only and for members: it can be one of the two.', $name ?? '(a command)'));
        }
        $this->resolvedAllowed = self::resolveAllowed($allowed);
        $this->resolvedSurfaces = self::resolveSurfaces($surfaces);
        $this->resolvedConfirmation = $confirmation instanceof ToolConfirmation
            ? $confirmation
            : ToolConfirmation::from($confirmation);
        $this->resolvedArgumentPolicy = $argumentPolicy instanceof ToolArgumentPolicy
            ? $argumentPolicy
            : ToolArgumentPolicy::from($argumentPolicy);
        // MCP reads destructiveHint and idempotentHint only when readOnlyHint
        // is false; a read-only tool destroys nothing and can be called again.
        $this->resolvedDestructive = !$readOnly && $destructive;
        $this->resolvedIdempotent = $readOnly || $idempotent;
    }

    /**
     * @param list<string>|string $surfaces
     * @return list<string>
     */
    private static function resolveSurfaces(array|string $surfaces): array
    {
        /** @var list<string>|string $resolved */
        $resolved = EnvValueResolver::resolve($surfaces);
        $parts = is_string($resolved) ? explode(',', $resolved) : $resolved;

        $out = [];
        foreach ($parts as $part) {
            // A list entry can itself resolve to a comma-separated string.
            foreach (explode(',', (string) $part) as $surface) {
                $surface = trim($surface);
                if ($surface === '' || in_array($surface, $out, true)) {
                    continue;
                }
                if ($surface === 'ui') {
                    throw new \ValueError("AsTool surface 'ui' is not a surface: a window the shell opens is an app of semitexa/os.");
                }
                if (preg_match('/^[a-z][a-z0-9_-]*$/', $surface) !== 1) {
                    throw new \ValueError(sprintf(
                        "AsTool surface '%s' is not a lowercase word; the framework's are %s.",
                        $surface,
                        implode(', ', self::SURFACES),
                    ));
                }
                $out[] = $surface;
            }
        }

        if ($out === []) {
            // A tool on no surface is in no list and says so nowhere; an unset
            // env var with no default lands here. allowed: false is how a tool
            // is turned off.
            throw new \ValueError(
                'AsTool surfaces must resolve to at least one surface; got an empty list. '
                . 'Use allowed: false to turn a tool off, and give env-driven surfaces a default.',
            );
        }

        return $out;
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
            default => throw new \ValueError(sprintf(
                'AsTool allowed must resolve to a boolean-like value, got "%s".',
                $resolved,
            )),
        };
    }
}
