<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Semitexa\Core\Attribute\CliOnly;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * Asks a #[CommandPrompt] on the terminal, a hidden one without echo. There is one only for an
 * interactive run whose input is a TTY: a pipe, a CI job or --no-interaction get none, so a
 * secret is typed by a person or not given at all (tk-console-payload-contract-design, S2).
 *
 * $helper asks the visible questions only. A hidden one goes to $hidden (HiddenAnswerReader on
 * STDIN by default), never to the helper: an application that must not be asked for a secret
 * says so with QuestionHelper::disableStty() or a non-interactive input, which both refuse it.
 *
 * Not yet @api: part of the console-on-payload proof (step S9 decides).
 */
#[CliOnly]
final class TerminalPayloadCommandPrompter implements PayloadCommandPrompter
{
    public function __construct(
        private readonly InputInterface $input,
        private readonly OutputInterface $output,
        private readonly QuestionHelper $helper = new QuestionHelper(),
        private readonly ?HiddenAnswerReader $hidden = null,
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
        $prompt = ($field->question ?? $field->field) . ': ';
        if ($field->hidden) {
            return $this->askHidden($prompt);
        }
        $question = new Question($prompt);
        // Kept as typed: only the Enter that ended the line is dropped below.
        $question->setTrimmable(false);
        $answer = $this->helper->ask($this->input, $this->output, $question);

        return is_scalar($answer) ? self::withoutLineEnd((string) $answer) : '';
    }

    /**
     * Read by HiddenAnswerReader, on STDIN alone, which keeps the terminal's echo and the
     * process's signal state whatever the read does (tk-console-hidden-prompt-terminal-state).
     */
    private function askHidden(string $prompt): string
    {
        // Asked only while the run may ask: interaction can be turned off after forTerminal(), and
        // once an answer was aborted (review, core#333).
        if (!$this->input->isInteractive()) {
            throw new RuntimeException('this run no longer asks questions.');
        }
        // Checked again here: the input's stream may have been replaced since forTerminal(), and
        // echo is turned off on STDIN only.
        $stream = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
        if ($stream !== null && (!defined('STDIN') || $stream !== STDIN)) {
            throw new RuntimeException('a hidden answer is read only from the process\'s own terminal, and this input reads another stream.');
        }
        // Asked where Symfony would ask, a console output's error output; a section keeps and
        // redraws what it is given, so its plain stream instead (review, core#331).
        $output = $this->output instanceof ConsoleOutputInterface ? $this->output->getErrorOutput() : $this->output;
        if ($output instanceof ConsoleSectionOutput) {
            $output = new StreamOutput($output->getStream(), $output->getVerbosity(), $output->isDecorated(), $output->getFormatter());
        }

        try {
            return ($this->hidden ?? HiddenAnswerReader::forStdin())->read($output, $prompt);
        } catch (HiddenAnswerAborted $e) {
            // Ended by the person: nothing more is asked in this run, hidden or not, as Symfony
            // stops asking once its input has ended.
            $this->input->setInteractive(false);

            throw $e;
        }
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
