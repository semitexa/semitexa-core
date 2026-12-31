<?php

declare(strict_types=1);

namespace Semitexa\Core\Cli;

use Semitexa\Core\Attribute\CliOnly;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Reads a hidden answer from the process's own terminal and gives the process back as it found
 * it: echo, the signal handlers and the async-signals mode, whether the read returns, throws or
 * is interrupted (tk-console-hidden-prompt-terminal-state).
 *
 * Symfony's hidden read leaves each of those to the code around it: a throw skips its restore, an
 * interrupt without pcntl ends the process with echo off, and its handlers stay async after it.
 * Here the read is refused when any of them cannot be kept: without pcntl and posix (an interrupt
 * could not be caught to turn echo back on), when the terminal settings cannot be read, or when
 * echo is still on after it was turned off. An answer of 4095 bytes or more is refused too: a
 * terminal's line ends there, so it may have been cut, and a cut secret is a wrong one.
 *
 * Not yet @api: part of the console-on-payload proof (step S9 decides).
 */
#[CliOnly]
final class HiddenAnswerReader
{
    /** The longest line a terminal hands over whole; one this long may have been cut. */
    public const LINE_LIMIT = 4095;

    /** At most this much typed input is dropped after an interrupt: a terminal holds far less. */
    private const DRAIN_LIMIT = 65536;

    /** @var array<int, mixed> */
    private array $previousHandlers = [];
    private ?bool $previousAsync = null;
    private ?string $savedTerminal = null;
    /** @var list<int> every signal that came during the read, in order, each once */
    private array $interruptedBy = [];
    /** @var list<int>|null the signal mask as the caller had it, before pcntl_signal() unblocked ours; only ours are put back from it */
    private ?array $entryMask = null;

    /**
     * @param resource $stream the terminal the answer is typed on
     * @param \Closure(string): ?string $stty runs `stty <arguments>` on that terminal and returns what it printed
     */
    public function __construct(
        private $stream,
        private readonly \Closure $stty,
        private readonly bool $signals,
    ) {
    }

    public static function forStdin(): self
    {
        if (!defined('STDIN') || !is_resource(STDIN)) {
            throw new RuntimeException('there is no standard input to read a hidden answer from.');
        }
        // An application that turned Symfony's stty use off has said the terminal is not to be
        // changed; Symfony then refuses a hidden question, and so does this (review, core#333).
        if (!self::symfonyMayUseStty()) {
            throw new RuntimeException('the application turned terminal control off (QuestionHelper::disableStty()), so a hidden answer is not read.');
        }

        return new self(
            STDIN,
            self::stty(...),
            function_exists('pcntl_signal') && function_exists('pcntl_async_signals') && function_exists('pcntl_signal_dispatch') && function_exists('pcntl_signal_get_handler') && function_exists('posix_kill') && function_exists('posix_getpid'),
        );
    }

    /**
     * Runs stty. A Ctrl-C goes to every process of the terminal's foreground group, this shell and
     * stty included: both ignore it, or the saved settings could stay unset while this process
     * holds the signal back (review, core#338). An ignored signal stays ignored across exec.
     */
    private static function stty(string $arguments): ?string
    {
        // No shell_exec (disable_functions): nothing is read, so the read is refused, never an Error.
        if (!function_exists('shell_exec')) {
            return null;
        }
        $out = shell_exec("trap '' INT QUIT TERM; stty " . $arguments . ' 2>/dev/null');

        return $out === false ? null : $out;
    }

    /**
     * @throws RuntimeException when the answer cannot be read hidden, the input closed, or the read was interrupted
     */
    public function read(OutputInterface $output, string $question): string
    {
        if (!$this->signals) {
            throw new RuntimeException('a hidden answer needs the pcntl and posix extensions, so that an interrupt cannot leave the terminal without echo.');
        }
        // Every reader, not only forStdin()'s: an injected one changes the terminal too (review, core#333).
        if (!self::symfonyMayUseStty()) {
            throw new RuntimeException('the application turned terminal control off (QuestionHelper::disableStty()), so a hidden answer is not read.');
        }
        $saved = trim((string) ($this->stty)('-g'));
        if ($saved === '') {
            throw new RuntimeException('the terminal settings could not be read, so echo could not be turned back on.');
        }
        $this->savedTerminal = $saved;
        $this->interruptedBy = [];
        $this->catchInterrupts();
        $failure = null;
        $line = '';
        try {
            ($this->stty)('-echo');
            if (!self::echoIsOff((string) ($this->stty)('-a'))) {
                throw new RuntimeException('the terminal did not turn echo off, so the answer is not read.');
            }
            $output->write($question);
            $line = $this->readLine();
        } catch (\Throwable $e) {
            $failure = $e;
        }
        $drained = $this->interruptedBy !== [];
        if ($drained) {
            try {
                $this->drainTyped();
            } catch (\Throwable) {
                // Optional cleanup: nothing it fails on keeps the terminal or the signals from coming back below (review, core#336).
            }
        }
        // Whatever happened above, an interrupt included: the terminal, the handlers and the mode
        // are given back first, and only then does a signal go on to the caller's handler.
        try {
            $this->restore($drained);
        } catch (\Throwable $e) {
            // A caller's handler that ran as its signal arrived during restore, or the terminal
            // runner, threw: the read still ends aborted, with that as its cause.
            $failure = new HiddenAnswerAborted('the read could not be ended cleanly.', 0, $e);
        }
        $signals = $this->interruptedBy;
        $this->interruptedBy = [];
        if ($signals !== []) {
            // Sent again from here, outside any handler: one raised inside a handler is lost (PHP
            // blocks signals while it dispatches). The default handler ends the process, whose
            // terminal is already back; one that returns leaves the read given up. Every one that
            // came is sent, so an ignored SIGINT does not swallow a SIGTERM before it (review, core#333).
            // A caller dispatching by hand gets each now, as Symfony's read handed it over during
            // the read, not at some later dispatch while another question waits (review, core#333).
            // A handler that throws stops neither the ones after it nor the abort: its exception is
            // kept as the cause.
            foreach (self::replayOrder($signals) as $signal) {
                try {
                    posix_kill(posix_getpid(), $signal);
                    if (!pcntl_async_signals()) {
                        pcntl_signal_dispatch();
                    }
                } catch (\Throwable $thrown) {
                    $failure = $thrown;
                }
            }
            $failure = new HiddenAnswerAborted('the answer was interrupted.', 0, $failure);
        }
        $output->writeln('');
        if ($failure !== null) {
            throw $failure;
        }
        $answer = TerminalPayloadCommandPrompter::withoutLineEnd($line);
        if (strlen($answer) >= self::LINE_LIMIT) {
            throw new RuntimeException(sprintf('the answer is %d bytes or longer, where a terminal may cut a line; give it another way.', self::LINE_LIMIT));
        }

        return $answer;
    }

    /** Symfony keeps the opt-out in a private static, with no reader; absent, nothing was turned off. */
    private static function symfonyMayUseStty(): bool
    {
        $class = new \ReflectionClass(\Symfony\Component\Console\Helper\QuestionHelper::class);

        return !$class->hasProperty('stty') || $class->getProperty('stty')->getValue() !== false;
    }

    /** Whether `stty -a` lists echo as off: "-echo", not "-echoe" or "echo". */
    public static function echoIsOff(string $settings): bool
    {
        return preg_match('/(?<![\w-])-echo(?![\w-])/', $settings) === 1;
    }

    /**
     * Read a byte at a time, each one waited for with a timeout: an interrupt is acted on between
     * two bytes, even on a terminal that hands over a partial line (non-canonical mode), where a
     * blocking line read would wait for the Enter with echo off (review, core#333). Stops at the
     * line end or the end of input. Past the limit the bytes are read and dropped up to the line
     * end, so a refused answer leaves nothing for the next question to read; read() refuses it.
     */
    private function readLine(): string
    {
        $line = '';
        while (true) {
            $this->giveUpIfInterrupted();
            $read = [$this->stream];
            $none = [];
            $ready = @stream_select($read, $none, $none, 0, 100_000);
            if ($ready === false || $ready === 0) {
                continue;
            }
            $byte = fread($this->stream, 1);
            if ($byte === false || $byte === '') {
                // An answer is a line ended by the person; one the input cut is no answer (review, core#333).
                throw new HiddenAnswerAborted($line === '' ? 'the input closed before an answer was given.' : 'the input closed before the answer\'s line was ended.');
            }
            if (strlen($line) <= self::LINE_LIMIT) {
                $line .= $byte;
            }
            if ($byte === "\n") {
                break;
            }
        }

        return $line;
    }

    /**
     * What was typed of the answer and not yet read, dropped before the terminal is given back:
     * left in the queue, the rest of a secret goes to whoever reads the terminal next, the shell
     * included (tk-hidden-answer-drain-input-on-interrupt). A Ctrl-C from the keyboard has the
     * terminal flush it already; a signal sent by another process does not. Out of canonical mode
     * a line not yet ended can be read, so the drain turns it off with no wait (restore() puts
     * the saved settings back) and reads what is there without blocking, bounded.
     */
    private function drainTyped(): void
    {
        // The stream's blocking mode is left alone: it belongs to the open file the shell shares,
        // and a process ended mid-drain would hand the shell non-blocking input (review, core#336).
        // No read waits anyway: each is made only after select() said bytes are there, and asks
        // for no more than that (below). In canonical mode, should the switch out of it not take,
        // an unended line never reads as ready, so the drain stops.
        try {
            ($this->stty)('-icanon min 0 time 0');
            for ($dropped = 0; $dropped < self::DRAIN_LIMIT;) {
                $read = [$this->stream];
                $none = [];
                if (@stream_select($read, $none, $none, 0, 0) !== 1) {
                    return;
                }
                // Only what is known to be there (review, core#336): what PHP holds already, or one
                // byte, which takes a single read of the descriptor select() called ready. A longer
                // read of a plain stream goes on to the descriptor once PHP's buffer is spent and
                // waits for a line end, should the switch out of canonical mode not have taken.
                $held = stream_get_meta_data($this->stream)['unread_bytes'];
                $bytes = fread($this->stream, max(1, min($held, self::DRAIN_LIMIT - $dropped)));
                if ($bytes === false || $bytes === '') {
                    return;
                }
                $dropped += strlen($bytes);
            }
        } catch (\Throwable) {
            // Best effort: the read is aborted either way, and restore() still runs.
        }
    }

    private function giveUpIfInterrupted(): void
    {
        if ($this->interruptedBy !== []) {
            throw new HiddenAnswerAborted('the answer was interrupted.');
        }
    }

    /**
     * The order the caller gets them in: every signal its own handler takes first, then the ignored,
     * and one that ends the process last. Those taken from the kernel's pending set come by number,
     * not as they arrived, so a SIGQUIT could otherwise end the process before the caller's SIGTERM
     * handler cleaned up (review, core#334). Each group keeps the order they came in.
     *
     * @param list<int> $signals
     * @return list<int>
     */
    private static function replayOrder(array $signals): array
    {
        $rank = static function (int $signal): int {
            $handler = pcntl_signal_get_handler($signal);

            return match (true) {
                $handler === \SIG_DFL => 2,
                $handler === \SIG_IGN => 1,
                default => 0,
            };
        };
        $ranked = [];
        foreach ($signals as $position => $signal) {
            $ranked[] = [$rank($signal), $position, $signal];
        }
        sort($ranked);

        return array_column($ranked, 2);
    }

    /**
     * An interrupt is only noted here: the read gives up at its next step, and read() restores
     * everything before the signal goes on. A handler that restored the terminal itself could be
     * followed by a setup step turning echo off again (review, core#333).
     */
    private function catchInterrupts(): void
    {
        $this->previousAsync = pcntl_async_signals();
        // The caller's mask, read before pcntl_signal() unblocks each of ours: a caller that held
        // SIGINT back gets it held back again once the read ends (review, core#334). Blocking ours
        // is how it is read; pcntl_signal() below unblocks them at once.
        if (function_exists('pcntl_sigprocmask')) {
            $entry = [];
            pcntl_sigprocmask(\SIG_BLOCK, [\SIGINT, \SIGQUIT, \SIGTERM], $entry);
            $this->entryMask = is_array($entry) ? array_values(array_filter($entry, 'is_int')) : [];
        }
        // Named here, after read()'s pcntl check: without pcntl the constants do not exist.
        foreach ([\SIGINT, \SIGQUIT, \SIGTERM] as $signal) {
            $this->previousHandlers[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $signal): void {
                if (!in_array($signal, $this->interruptedBy, true)) {
                    $this->interruptedBy[] = $signal;
                }
            });
        }
        pcntl_async_signals(true);
    }

    /**
     * Gives back the terminal, the handlers and the mode, all of them whatever throws: a terminal
     * runner that fails, or a caller's handler a signal reaches once it is back (review, core#333).
     * Signals are not dispatched until the handlers are all back: the mode goes off first, and the
     * caller's own comes back last. The first exception is rethrown once everything is back.
     *
     * @param bool $drained whether what was typed and not read is dropped already
     */
    private function restore(bool $drained): void
    {
        $thrown = null;
        // Ours are held back by the kernel through the handback, and those that came are taken as
        // interrupts: one raised during the dispatch below, or after it, would otherwise reach the
        // caller's handler only at its own next dispatch, after the answer was returned
        // (tk-hidden-answer-signal-window-after-dispatch). What PHP leaves open is the moment
        // between that collection and pcntl_signal() giving the handler back, which unblocks the
        // signal. Without sigtimedwait (macOS) the dispatch below is all there is.
        $held = array_keys($this->previousHandlers);
        $holding = $held !== [] && function_exists('pcntl_sigprocmask') && function_exists('pcntl_sigtimedwait');
        if ($holding) {
            pcntl_sigprocmask(\SIG_BLOCK, $held);
        }
        if ($this->previousAsync !== null) {
            pcntl_async_signals(false);
        }
        $this->giveTerminalBack($thrown);
        $this->collectQueued($held, $holding, $thrown);
        // A signal that came during the give-back, its stty call included, found the line read and
        // the rest of the secret still queued (tk-hidden-answer-drain-after-signal-in-restore). The
        // drain leaves canonical mode, so it runs while the signals are still ours: one that ends
        // the process could otherwise leave the shell that mode (review, core#338).
        if (!$drained && $this->interruptedBy !== []) {
            $this->drainTyped();
            $this->giveTerminalBack($thrown);
            $this->collectQueued($held, $holding, $thrown);
        }
        $this->savedTerminal = null;
        foreach ($this->previousHandlers as $signal => $handler) {
            pcntl_signal($signal, is_int($handler) || is_callable($handler) ? $handler : \SIG_DFL);
        }
        $this->previousHandlers = [];
        // Ours as the caller had them, not as pcntl_signal() left them (review, core#334). Only
        // ours: a whole-mask restore would undo what the caller, or its terminal runner, did to
        // any other signal meanwhile.
        if ($this->entryMask !== null) {
            $blocked = array_values(array_intersect([\SIGINT, \SIGQUIT, \SIGTERM], $this->entryMask));
            $open = array_values(array_diff([\SIGINT, \SIGQUIT, \SIGTERM], $this->entryMask));
            if ($blocked !== []) {
                pcntl_sigprocmask(\SIG_BLOCK, $blocked);
            }
            if ($open !== []) {
                pcntl_sigprocmask(\SIG_UNBLOCK, $open);
            }
            $this->entryMask = null;
        }
        if ($this->previousAsync !== null) {
            $async = $this->previousAsync;
            $this->previousAsync = null;
            try {
                pcntl_async_signals($async);
            } catch (\Throwable $e) {
                $thrown ??= $e;
            }
        }
        if ($thrown !== null) {
            throw $thrown;
        }
    }

    /** Puts the saved terminal settings back; the first exception is kept in $thrown. */
    private function giveTerminalBack(?\Throwable &$thrown): void
    {
        if ($this->savedTerminal === null) {
            return;
        }
        try {
            ($this->stty)(escapeshellarg($this->savedTerminal) . ' 2>/dev/null || stty sane');
        } catch (\Throwable $e) {
            $thrown ??= $e;
        }
    }

    /**
     * Takes every signal of ours that came so far as an interrupt; the handlers are still ours.
     *
     * @param list<int> $held
     */
    private function collectQueued(array $held, bool $holding, ?\Throwable &$thrown): void
    {
        // A signal that came while dispatch was off sits queued: dispatched here, our handler still
        // takes it, so it ends the read as an interrupt instead of reaching the caller's handler at
        // some later dispatch, after an answer was returned (review, core#333).
        // A caller's handler for some other signal may run here and throw: kept, so the handlers and
        // the mode below are still given back (review, core#333).
        if ($this->previousHandlers !== []) {
            try {
                pcntl_signal_dispatch();
                // @phpstan-ignore catch.neverThrown (the handlers it runs are what throw)
            } catch (\Throwable $e) {
                $thrown ??= $e;
            }
        }
        if ($holding) {
            // Taken before the handlers go back: pcntl_signal() unblocks the signal it sets, so one
            // still held then would slip into PHP's own queue and reach the caller's handler later.
            // One nanosecond: no wait, the least it takes (a zero timeout is a ValueError).
            $info = [];
            while (is_int($signal = pcntl_sigtimedwait($held, $info, 0, 1)) && $signal > 0) {
                if (!in_array($signal, $this->interruptedBy, true)) {
                    $this->interruptedBy[] = $signal;
                }
            }
        }
    }
}
