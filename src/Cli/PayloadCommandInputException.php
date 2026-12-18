<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

/**
 * The input of a payload command did not make a valid payload: every field at fault, named as
 * the console names it (--option, argument, prompt), with what was wrong. The run exits
 * PayloadCommandInput::INVALID (tk-console-payload-contract-design, step S2).
 *
 * Not yet @api: part of the console-on-payload proof (step S9 decides).
 */
final class PayloadCommandInputException extends \RuntimeException
{
    /** @param non-empty-array<string, non-empty-list<string>> $errors */
    public function __construct(private readonly array $errors)
    {
        $lines = [];
        foreach ($errors as $name => $messages) {
            foreach ($messages as $message) {
                $lines[] = "  {$name}: {$message}";
            }
        }
        parent::__construct("Invalid input:\n" . implode("\n", $lines));
    }

    /** @return non-empty-array<string, non-empty-list<string>> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function exitCode(): int
    {
        return PayloadCommandInput::INVALID;
    }
}
