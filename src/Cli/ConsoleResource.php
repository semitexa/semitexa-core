<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * What a console command's handler returns: its answer as lines and an optional table, the
 * notices beside it, and the exit code when it is not 0. The handler writes no output itself;
 * the console renders this as text, or as one JSON document under --json, which is the stable
 * contract (the text may change).
 *
 * Each with*() returns a changed copy.
 *
 * Not yet @api: part of the console-on-payload proof (tk-console-payload-contract-design, S9).
 */
final class ConsoleResource implements HasExitCode
{
    /**
     * @param list<string> $lines
     * @param list<ConsoleNotice> $notices
     * @param int<0, 255> $exitCode
     */
    private function __construct(
        private readonly array $lines = [],
        private readonly array $notices = [],
        private readonly ?ConsoleTable $table = null,
        private readonly int $exitCode = 0,
    ) {
    }

    public static function lines(string ...$lines): self
    {
        return new self(array_values($lines));
    }

    public function withLine(string $line): self
    {
        return new self([...$this->lines, $line], $this->notices, $this->table, $this->exitCode);
    }

    public function withNotice(ConsoleNoticeLevel $level, string $message): self
    {
        return new self($this->lines, [...$this->notices, new ConsoleNotice($level, $message)], $this->table, $this->exitCode);
    }

    /**
     * @param class-string $rowClass the class whose #[CommandColumn] properties are the columns
     * @param iterable<mixed> $rows
     */
    public function withTable(string $rowClass, iterable $rows): self
    {
        return new self($this->lines, $this->notices, ConsoleTable::of($rowClass, $rows), $this->exitCode);
    }

    public function withExitCode(int $exitCode): self
    {
        if ($exitCode < 0 || $exitCode > 255) {
            throw new \InvalidArgumentException(sprintf('An exit code is 0 to 255, not %d.', $exitCode));
        }

        return new self($this->lines, $this->notices, $this->table, $exitCode);
    }

    /** @return list<string> */
    public function getLines(): array
    {
        return $this->lines;
    }

    /** @return list<ConsoleNotice> */
    public function getNotices(): array
    {
        return $this->notices;
    }

    public function getTable(): ?ConsoleTable
    {
        return $this->table;
    }

    public function exitCode(): int
    {
        return $this->exitCode;
    }
}
