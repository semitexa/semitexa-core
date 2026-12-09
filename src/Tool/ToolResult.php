<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * What a tool call returns: text for the model to read, whether it is an
 * error, and optional structured data. The shape of an MCP tool result.
 */
final readonly class ToolResult
{
    /**
     * @param array<string, mixed>|null $structured an object for MCP's structuredContent: string keys,
     *        and an empty array is sent as an empty object
     */
    public function __construct(
        public string $text,
        public bool $isError = false,
        public ?array $structured = null,
    ) {}

    /** @param array<string, mixed>|null $structured */
    public static function text(string $text, ?array $structured = null): self
    {
        return new self($text, false, $structured);
    }

    public static function error(string $text): self
    {
        return new self($text, true);
    }

    /** MCP's structuredContent: an object even when empty, or null when there is none. */
    public function structuredContent(): ?object
    {
        return $this->structured === null ? null : (object) $this->structured;
    }
}
