<?php

declare(strict_types=1);

namespace Semitexa\Core\Application\Service\Check;

/** One thing wrong with an app's code, and where. */
final readonly class AppProblem
{
    /** @param string|null $file relative to the project; null when nothing names a file */
    public function __construct(
        public string $check,
        public string $message,
        public ?string $file = null,
        public ?int $line = null,
    ) {}

    /** @return array{check: string, file: string|null, line: int|null, message: string} */
    public function toArray(): array
    {
        return ['check' => $this->check, 'file' => $this->file, 'line' => $this->line, 'message' => $this->message];
    }
}
