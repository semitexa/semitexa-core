<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * Asks a #[CommandPrompt] on the terminal, a hidden one without echo. There is one only for an
 * interactive run whose input is a TTY: a pipe, a CI job or --no-interaction get none, so a
 * secret is typed by a person or not given at all (tk-console-payload-contract-design, S2).
 *
 * Not yet @api: part of the console-on-payload proof (step S9 decides).
 */
final class TerminalPayloadCommandPrompter implements PayloadCommandPrompter
{
    public function __construct(
        private readonly InputInterface $input,
        private readonly OutputInterface $output,
        private readonly QuestionHelper $helper = new QuestionHelper(),
    ) {
    }

    /** The prompter for this run, or null when it has no terminal to ask on. */
    public static function forTerminal(InputInterface $input, OutputInterface $output): ?self
    {
        if (!$input->isInteractive()) {
            return null;
        }
        // Only the process's own terminal: Symfony reads a given stream but turns echo off on
        // STDIN, so a hidden answer read from any other TTY would be shown (review, core#331).
        $stdin = defined('STDIN') ? STDIN : null;
        $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
        if ($stream !== null && $stream !== $stdin) {
            return null;
        }

        return is_resource($stdin) && stream_isatty($stdin) ? new self($input, $output) : null;
    }

    public function ask(PayloadCommandField $field): string
    {
        $question = new Question(($field->question ?? $field->field) . ': ');
        if ($field->hidden) {
            // Never shown, not even when the terminal cannot hide it; kept as typed.
            $question->setHidden(true);
            $question->setHiddenFallback(false);
            $question->setTrimmable(false);
        }
        $answer = $this->helper->ask($this->input, $this->output, $question);

        return is_scalar($answer) ? (string) $answer : '';
    }
}
