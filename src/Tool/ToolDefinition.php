<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * One tool as the registry read it: what MCP's tools/list says about it, and
 * the host's policy for calling it.
 */
final readonly class ToolDefinition
{
    /**
     * @param array<string, mixed> $inputSchema a JSON Schema object
     * @param list<string> $surfaces
     * @param class-string $class
     */
    public function __construct(
        public string $name,
        public ?string $title,
        public string $summary,
        public string $useWhen,
        public string $avoidWhen,
        public array $inputSchema,
        public bool $readOnly,
        public bool $destructive,
        public bool $idempotent,
        public bool $openWorld,
        public ToolConfirmation $confirmation,
        public bool $supportsDryRun,
        public ToolArgumentPolicy $argumentPolicy,
        public array $surfaces,
        public bool $operatorOnly,
        public string $class,
        /** The console command it runs, or null for a {@see ToolInterface} tool. */
        public ?string $command,
        /** Who it is for: staff (the default) or members too. */
        public ToolAudience $audience = ToolAudience::Staff,
    ) {}

    /** MCP's description: the summary, then when to use the tool and when not to. */
    public function description(): string
    {
        $parts = [$this->summary];
        if ($this->useWhen !== '') {
            $parts[] = 'Use when: ' . $this->useWhen;
        }
        if ($this->avoidWhen !== '') {
            $parts[] = 'Avoid when: ' . $this->avoidWhen;
        }

        return trim(implode("\n", $parts));
    }

    /** @return array{readOnlyHint: bool, destructiveHint: bool, idempotentHint: bool, openWorldHint: bool, title?: string} */
    public function annotations(): array
    {
        $annotations = [
            'readOnlyHint' => $this->readOnly,
            'destructiveHint' => $this->destructive,
            'idempotentHint' => $this->idempotent,
            'openWorldHint' => $this->openWorld,
        ];
        if ($this->title !== null) {
            $annotations['title'] = $this->title;
        }

        return $annotations;
    }

    /**
     * The name an MCP client sees. MCP tool names take letters, digits, '_',
     * '-' and '.', so a command's ':' becomes '.' (cache:clear is cache.clear)
     * and anything else outside the set becomes '_'.
     */
    public function mcpName(): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_.-]/', '_', str_replace(':', '.', $this->name));
    }

    public function isOn(string $surface): bool
    {
        return in_array($surface, $this->surfaces, true);
    }

    /**
     * The tool as an entry of MCP's tools/list.
     *
     * @return array<string, mixed>
     */
    public function toMcp(): array
    {
        $tool = ['name' => $this->mcpName()];
        if ($this->title !== null) {
            $tool['title'] = $this->title;
        }
        $tool['description'] = $this->description();
        $tool['inputSchema'] = $this->inputSchema;
        $tool['annotations'] = $this->annotations();

        return $tool;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'title' => $this->title,
            'description' => $this->description(),
            'input_schema' => $this->inputSchema,
            'annotations' => $this->annotations(),
            'confirmation' => $this->confirmation->value,
            'supports_dry_run' => $this->supportsDryRun,
            'argument_policy' => $this->argumentPolicy->value,
            'surfaces' => $this->surfaces,
            'operator_only' => $this->operatorOnly,
            'class' => $this->class,
            'command' => $this->command,
        ];
    }
}
