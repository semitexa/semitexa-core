<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Terminal;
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
        // Kept as typed, hidden or not: only the Enter that ended the line is dropped below.
        $question->setTrimmable(false);
        $output = $this->output;
        $restore = null;
        if ($field->hidden) {
            // Never shown, not even when the terminal cannot hide it.
            $question->setHidden(true);
            $question->setHiddenFallback(false);
            // A section keeps what it is given and redraws it: Symfony adds the answer to it,
            // so a hidden one is asked on the plain stream instead. Symfony asks on a console
            // output's error output, so that is the one looked at (review, core#331).
            $effective = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            if ($effective instanceof ConsoleSectionOutput) {
                $output = new StreamOutput($effective->getStream(), $effective->getVerbosity(), $effective->isDecorated(), $effective->getFormatter());
            }
            // Symfony turns echo back on only after a read that returns: a closed input (Ctrl-D)
            // throws first and would leave the terminal blind (review, core#331).
            if (Terminal::hasSttyAvailable() && is_string($state = shell_exec('stty -g 2>/dev/null')) && trim($state) !== '') {
                $restore = trim($state);
            }
        }
        try {
            $answer = $this->helper->ask($this->input, $output, $question);
        } catch (\Throwable $e) {
            if ($restore !== null) {
                shell_exec('stty ' . escapeshellarg($restore) . ' 2>/dev/null || stty sane');
            }
            throw $e;
        }

        return is_scalar($answer) ? self::withoutLineEnd((string) $answer) : '';
    }

    /** The answer without the newline that ended it, which an untrimmed read keeps (review, core#331). */
    public static function withoutLineEnd(string $answer): string
    {
        if (str_ends_with($answer, "\r\n")) {
            return substr($answer, 0, -2);
        }

        return str_ends_with($answer, "\n") ? substr($answer, 0, -1) : $answer;
    }
}
