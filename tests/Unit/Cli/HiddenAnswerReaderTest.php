<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Cli;

use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Cli\HiddenAnswerAborted;
use Semitexa\Core\Cli\HiddenAnswerReader;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * tk-console-hidden-prompt-terminal-state: the hidden read gives the process back its echo, signal
 * handlers and async-signals mode however it ends, and refuses what it cannot keep hidden. The
 * terminal is a socket pair (selectable, as a TTY is) and stty a recorder.
 */
#[RequiresPhpExtension('pcntl')]
#[RequiresPhpExtension('posix')]
final class HiddenAnswerReaderTest extends TestCase
{
    private const ECHO_OFF = 'speed 38400 baud; line = 0; -echo echoe echok -echonl icanon';

    /** @var list<string> */
    private array $stty = [];
    private mixed $handler = null;
    private bool $async = false;
    /** @var list<int> the process's signal mask before the test */
    private array $mask = [];
    /** @var list<resource> the typing ends of terminals left open */
    private array $keep = [];

    /** A test's own directory, removed with what is in it however the test ends (review, core#336). */
    private ?string $scratch = null;

    protected function setUp(): void
    {
        $this->handler = pcntl_signal_get_handler(\SIGINT);
        $this->mask = self::mask();
        $this->async = pcntl_async_signals();
        pcntl_async_signals(false);
    }

    protected function tearDown(): void
    {
        pcntl_signal(\SIGINT, is_int($this->handler) || is_callable($this->handler) ? $this->handler : \SIG_DFL);
        // pcntl_signal() unblocks SIGINT: the mask goes back after it (review, core#334).
        pcntl_sigprocmask(\SIG_SETMASK, $this->mask);
        pcntl_async_signals($this->async);
        foreach ($this->keep as $typing) {
            fclose($typing);
        }
        if ($this->scratch !== null) {
            // scandir, not glob: a TMPDIR holding [1] would be read as a pattern (review, core#336).
            foreach (scandir($this->scratch) ?: [] as $file) {
                if ($file !== '.' && $file !== '..') {
                    @unlink($this->scratch . '/' . $file);
                }
            }
            @rmdir($this->scratch);
            $this->scratch = null;
        }
    }

    /** A reader over a terminal that has $typed waiting, with echo turned off as asked. */
    /** $typed null: the input is closed with nothing typed. */
    public static function reading(?string $typed, ?string $settings = self::ECHO_OFF, bool $signals = true): HiddenAnswerReader
    {
        return (new self('reader'))->reader($typed, $settings, $signals);
    }

    #[Test]
    public function it_reads_the_line_and_gives_every_setting_back(): void
    {
        $previous = static function (int $signal): void {
        };
        pcntl_signal(\SIGINT, $previous);

        $answer = $this->reader(" s3 cret \n")->read($output = new BufferedOutput(), 'Token: ');

        self::assertSame(' s3 cret ', $answer, 'kept as typed, without the Enter');
        self::assertSame("Token: \n", $output->fetch());
        self::assertSame(['-g', '-echo', '-a', "'saved-state' 2>/dev/null || stty sane"], $this->stty);
        self::assertSame($previous, pcntl_signal_get_handler(\SIGINT), 'the caller\'s handler is back');
        self::assertFalse(pcntl_async_signals(), 'the caller\'s async-signals mode is back');
    }

    #[Test]
    public function a_closed_input_throws_and_still_gives_every_setting_back(): void
    {
        $previous = static function (int $signal): void {
        };
        pcntl_signal(\SIGINT, $previous);
        $reader = $this->reader(null);

        try {
            $reader->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the input closed before an answer was given.', $e->getMessage());
        }
        self::assertSame("'saved-state' 2>/dev/null || stty sane", end($this->stty), 'echo is back on');
        self::assertSame($previous, pcntl_signal_get_handler(\SIGINT));
        self::assertFalse(pcntl_async_signals());
    }

    #[Test]
    public function an_interrupt_turns_echo_back_on_before_the_callers_handler_runs(): void
    {
        $seen = [];
        $previous = function (int $signal) use (&$seen): void {
            $seen[] = [$signal, end($this->stty)];
        };
        pcntl_signal(\SIGINT, $previous);
        // The signal arrives while the read waits on a terminal with nothing typed.
        $reader = $this->reader('', interruptOn: '-a');

        try {
            $reader->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        }
        // No dispatch here: the reader hands the signal over before it throws (review, core#333).

        self::assertSame([[\SIGINT, "'saved-state' 2>/dev/null || stty sane"]], $seen, 'the caller\'s handler ran once, with echo already back on');
        self::assertSame($previous, pcntl_signal_get_handler(\SIGINT));
        self::assertFalse(pcntl_async_signals());
    }

    /** tk-hidden-answer-drain-input-on-interrupt: what was typed and not read is not left for the next reader. */
    #[Test]
    public function an_interrupted_read_leaves_none_of_the_typed_answer_queued(): void
    {
        pcntl_signal(\SIGINT, static function (): void {
        });
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$terminal, $typing] = $pair;
        fwrite($typing, "s3cret-rest\nnext line\n");
        $stty = function (string $arguments): ?string {
            if ($arguments === '-a') {
                posix_kill(posix_getpid(), \SIGINT); // sent by another process: the terminal flushed nothing
            }
            $this->stty[] = $arguments;

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        try {
            (new HiddenAnswerReader($terminal, $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        }

        self::assertTrue(stream_get_meta_data($terminal)['blocked'], 'the stream\'s blocking mode, which the shell shares, is left as it was (review, core#336)');
        stream_set_blocking($terminal, false);
        self::assertSame('', (string) fread($terminal, 100), 'the next reader gets nothing of it');
        self::assertSame(['-g', '-echo', '-a', '-icanon min 0 time 0', "'saved-state' 2>/dev/null || stty sane"], $this->stty, 'read out of canonical mode, then the saved settings back');
        fclose($typing);
    }

    /**
     * tk-hidden-answer-drain-after-signal-in-restore (review, core#336): the line is read, more of
     * the secret is queued, and the signal comes during the give-back's stty call, after read()'s
     * drain check. The rest is dropped all the same before the caller's handler gets the signal.
     */
    #[Test]
    public function an_interrupt_during_the_give_back_leaves_none_of_the_typed_rest_queued(): void
    {
        $seen = [];
        pcntl_signal(\SIGINT, static function (int $signal) use (&$seen): void {
            $seen[] = $signal;
        });
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$terminal, $typing] = $pair;
        fwrite($typing, "s3cret\nrest-of-secret\n");
        $stty = function (string $arguments): ?string {
            if ($arguments === "'saved-state' 2>/dev/null || stty sane" && !in_array($arguments, $this->stty, true)) {
                posix_kill(posix_getpid(), \SIGINT);
            }
            $this->stty[] = $arguments;

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        $ended = null;
        try {
            (new HiddenAnswerReader($terminal, $stty, true))->read(new BufferedOutput(), 'Token: ');
        } catch (HiddenAnswerAborted $e) {
            $ended = $e->getMessage();
        }

        stream_set_blocking($terminal, false);
        self::assertSame(
            ['the answer was interrupted.', '', [\SIGINT], ['-g', '-echo', '-a', "'saved-state' 2>/dev/null || stty sane", '-icanon min 0 time 0', "'saved-state' 2>/dev/null || stty sane"]],
            [$ended, (string) fread($terminal, 100), $seen, $this->stty],
            'aborted, nothing of the rest left for the next reader, the handler had it once, and the saved settings came back last',
        );
        fclose($typing);
    }

    /**
     * Review, core#338: a second signal during that late drain waits until the saved settings are
     * back. In a child, with the default handler: the signal ends it, and what its terminal was
     * told is in a file by then.
     */
    #[Test]
    #[RequiresFunction('pcntl_sigprocmask')]
    #[RequiresFunction('pcntl_sigtimedwait')]
    public function a_second_signal_during_the_late_drain_waits_for_the_saved_settings(): void
    {
        $this->scratch = sys_get_temp_dir() . '/hidden-answer-' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0o700);
        $log = $this->scratch . '/stty';
        $terminal = $this->terminal("s3cret\nrest-of-secret\n");
        $child = pcntl_fork();
        if ($child === -1) {
            self::fail('no child could be started');
        }
        if ($child === 0) {
            pcntl_signal(\SIGINT, static function (): void {
            });
            pcntl_signal(\SIGTERM, \SIG_DFL);
            $given = false;
            $stty = static function (string $arguments) use ($log, &$given): ?string {
                file_put_contents($log, $arguments . "\n", \FILE_APPEND);
                if (str_starts_with($arguments, "'saved-state'") && !$given) {
                    $given = true;
                    posix_kill(posix_getpid(), \SIGINT);
                }
                if (str_starts_with($arguments, '-icanon')) {
                    posix_kill(posix_getpid(), \SIGTERM);
                }

                return match ($arguments) {
                    '-g' => "saved-state\n",
                    '-a' => self::ECHO_OFF,
                    default => null,
                };
            };
            try {
                (new HiddenAnswerReader($terminal, $stty, true))->read(new BufferedOutput(), 'Token: ');
            } catch (\Throwable) {
            }
            // Not reached: SIGTERM ends the child. SIGKILL, so that PHPUnit's own shutdown never runs here.
            posix_kill(posix_getpid(), \SIGKILL);
        }
        pcntl_waitpid($child, $status);

        self::assertSame(
            [\SIGTERM, ['-g', '-echo', '-a', "'saved-state' 2>/dev/null || stty sane", '-icanon min 0 time 0', "'saved-state' 2>/dev/null || stty sane"]],
            [is_int($status) ? pcntl_wtermsig($status) : null, file($log, \FILE_IGNORE_NEW_LINES)],
            'the second signal ended the process only once the saved settings were back',
        );
    }

    /**
     * Review, core#336: on a plain stream (a FIFO here, as STDIN is one), a read longer than what PHP
     * holds goes on to the descriptor and waits for more. The drain asks for no more than is there.
     */
    #[Test]
    public function the_drain_never_waits_on_a_plain_stream_with_bytes_held(): void
    {
        // A directory only this user reaches: no other user can plant a link where the report is written (review, core#336).
        $dir = sys_get_temp_dir() . '/hidden-answer-' . getmypid() . '-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($dir, 0700));
        $this->scratch = $dir;
        $fifo = $dir . '/terminal';
        self::assertTrue(posix_mkfifo($fifo, 0600));
        $terminal = fopen($fifo, 'r+'); // r+: a writer stays open, so a read past the bytes waits, as a terminal does
        self::assertIsResource($terminal);
        fwrite($terminal, "earlier line\nrest-of-secret");
        self::assertSame("earlier line\n", fgets($terminal), 'PHP now holds the rest');
        // In a child: a drain that waits would hang this run, not fail it. The child says what it saw.
        $report = $dir . '/report.json';
        $child = pcntl_fork();
        self::assertNotSame(-1, $child);
        if ($child === 0) {
            pcntl_signal(\SIGINT, static function (): void {
            });
            $calls = [];
            $stty = static function (string $arguments) use (&$calls): ?string {
                $calls[] = $arguments;
                if ($arguments === '-a') {
                    posix_kill(posix_getpid(), \SIGINT);
                }

                return match ($arguments) {
                    '-g' => "saved-state\n",
                    '-a' => self::ECHO_OFF,
                    default => null,
                };
            };
            $ended = 'no exception';
            try {
                (new HiddenAnswerReader($terminal, $stty, true))->read(new BufferedOutput(), 'Token: ');
            } catch (\Throwable $e) {
                $ended = $e::class;
            }
            stream_set_blocking($terminal, false);
            file_put_contents($report, (string) json_encode([
                'ended' => $ended,
                'drained' => in_array('-icanon min 0 time 0', $calls, true),
                'held' => stream_get_meta_data($terminal)['unread_bytes'],
                'left' => (string) fread($terminal, 100),
            ]));
            posix_kill(posix_getpid(), \SIGKILL); // no PHPUnit shutdown in the child
        }

        $deadline = microtime(true) + 3.0;
        $done = 0;
        while ($done === 0 && microtime(true) < $deadline) {
            usleep(20_000);
            $done = pcntl_waitpid($child, $status, \WNOHANG);
        }
        if ($done === 0) {
            posix_kill($child, \SIGKILL);
            pcntl_waitpid($child, $status);
        }
        fclose($terminal);
        $seen = is_file($report) ? json_decode((string) file_get_contents($report), true) : null;

        self::assertSame($child, $done, 'the drain returned without waiting for more input');
        self::assertSame(['ended' => HiddenAnswerAborted::class, 'drained' => true, 'held' => 0, 'left' => ''], $seen, 'aborted, drained, and nothing of the answer left');
    }

    /** Review, core#336: a drain that fails keeps neither the terminal nor the signals from coming back, and the read still ends aborted. */
    #[Test]
    public function a_drain_that_fails_still_gives_everything_back(): void
    {
        $seen = 0;
        $handler = static function () use (&$seen): void {
            ++$seen;
        };
        pcntl_signal(\SIGINT, $handler);
        $stty = function (string $arguments): ?string {
            if ($arguments === '-a') {
                posix_kill(posix_getpid(), \SIGINT);
            }
            $this->stty[] = $arguments;
            if ($arguments === '-icanon min 0 time 0') {
                throw new \Error('Call to undefined function stream_set_blocking()');
            }

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        try {
            (new HiddenAnswerReader($this->terminal('typed'), $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (\Semitexa\Core\Cli\HiddenAnswerAborted $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        }

        self::assertSame(['-g', '-echo', '-a', '-icanon min 0 time 0', "'saved-state' 2>/dev/null || stty sane"], $this->stty, 'the drain ran and failed, then the saved settings came back last (review, core#336)');
        self::assertSame(1, $seen, 'the caller\'s handler got its signal');
        self::assertSame($handler, pcntl_signal_get_handler(\SIGINT));
    }

    /** Review, core#333: every signal that came is handed on, an ignored SIGINT does not swallow a SIGTERM before it. */
    #[Test]
    public function every_signal_that_came_during_the_read_is_handed_on(): void
    {
        $term = pcntl_signal_get_handler(\SIGTERM);
        $seen = [];
        pcntl_signal(\SIGTERM, static function (int $signal) use (&$seen): void {
            $seen[] = $signal;
        });
        pcntl_signal(\SIGINT, static function (int $signal) use (&$seen): void {
            $seen[] = $signal;
        });
        $stty = static function (string $arguments): ?string {
            if ($arguments === '-echo') {
                posix_kill(posix_getpid(), \SIGTERM);
            }
            if ($arguments === '-a') {
                posix_kill(posix_getpid(), \SIGINT);
            }

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        try {
            (new HiddenAnswerReader($this->terminal(''), $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        } finally {
            pcntl_signal(\SIGTERM, $term);
        }

        self::assertSame([\SIGTERM, \SIGINT], $seen);
    }

    /** Review, core#333: a signal that came while the terminal was given back still ends the read, in a caller that dispatches by hand. */
    #[Test]
    public function an_interrupt_during_the_give_back_ends_the_read(): void
    {
        $seen = [];
        pcntl_signal(\SIGINT, static function (int $signal) use (&$seen): void {
            $seen[] = $signal;
        });

        try {
            $this->reader("s3cret\n", interruptOn: "'saved-state' 2>/dev/null || stty sane")->read(new BufferedOutput(), 'Token: ');
            self::fail('an answer was returned');
        } catch (HiddenAnswerAborted $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        }

        self::assertSame([\SIGINT], $seen, 'the caller\'s handler had it, once');
    }

    /**
     * tk-hidden-answer-signal-window-after-dispatch: an interrupt that comes once the give-back's
     * dispatch has run still ends the read. Here a caller's SIGUSR1 handler, run by that dispatch,
     * sends it.
     */
    #[Test]
    #[RequiresFunction('pcntl_sigprocmask')]
    #[RequiresFunction('pcntl_sigtimedwait')]
    public function an_interrupt_after_the_give_backs_dispatch_still_ends_the_read(): void
    {
        // Without sigtimedwait (macOS) only the dispatch collects, and this signal stays queued,
        // so the test needs both (review, core#334).
        $original = self::mask();
        $usr1 = pcntl_signal_get_handler(\SIGUSR1);
        $seen = [];
        pcntl_signal(\SIGUSR1, static function (): void {
            posix_kill(posix_getpid(), \SIGINT);
        });
        pcntl_signal(\SIGINT, static function (int $signal) use (&$seen): void {
            $seen[] = $signal;
        });
        $sent = false;
        // Once: the give-back's stty runs again after a drain (tk-hidden-answer-drain-after-signal-in-restore).
        $stty = static function (string $arguments) use (&$sent): ?string {
            if (!$sent && str_starts_with($arguments, "'saved-state'")) {
                $sent = true;
                posix_kill(posix_getpid(), \SIGUSR1);
            }

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        // As the reader finds it: installing the handlers above unblocks those two (review, core#334).
        $before = self::mask();

        try {
            (new HiddenAnswerReader($this->terminal("s3cret\n"), $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('an answer was returned');
        } catch (HiddenAnswerAborted $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        } finally {
            pcntl_signal(\SIGUSR1, $usr1);
            $after = self::mask();
            pcntl_sigprocmask(\SIG_SETMASK, $original);
        }

        self::assertSame([\SIGINT], $seen, 'handed on to the caller once');
        self::assertSame($before, $after, 'the signal mask is given back as it was');
    }

    /** Review, core#334: a caller that held SIGQUIT back before the read has it held back after. */
    #[Test]
    public function a_signal_the_caller_held_back_is_held_back_again_after_the_read(): void
    {
        $before = self::mask();
        pcntl_sigprocmask(\SIG_BLOCK, [\SIGQUIT]);
        $entry = self::mask();
        try {
            $answer = $this->reader("s3cret\n")->read(new BufferedOutput(), 'Token: ');
            $after = self::mask();
        } finally {
            pcntl_sigprocmask(\SIG_SETMASK, $before);
        }

        $expected = array_values(array_unique([...$before, \SIGQUIT]));
        sort($expected);
        self::assertSame('s3cret', $answer);
        self::assertSame($expected, $entry, 'the caller holds SIGQUIT back on entry');
        self::assertSame($entry, $after, 'SIGQUIT is blocked again, as it was on entry');
    }

    /** Review, core#334: a signal the reader never took, blocked by the terminal runner meanwhile, stays blocked. */
    #[Test]
    public function a_block_the_caller_sets_on_another_signal_during_the_read_is_kept(): void
    {
        $before = self::mask();
        $stty = static function (string $arguments): ?string {
            if (str_starts_with($arguments, "'saved-state'")) {
                pcntl_sigprocmask(\SIG_BLOCK, [\SIGUSR2]);
            }

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };
        try {
            $answer = (new HiddenAnswerReader($this->terminal("s3cret\n"), $stty, true))->read(new BufferedOutput(), 'Token: ');
            $after = self::mask();
        } finally {
            pcntl_sigprocmask(\SIG_SETMASK, $before);
        }

        $expected = array_values(array_unique([...$before, \SIGUSR2]));
        sort($expected);
        self::assertSame('s3cret', $answer);
        self::assertSame($expected, $after, 'SIGUSR2 is still blocked, as the runner left it');
    }

    /**
     * Review, core#334: those taken from the kernel come by number, not by arrival, so the caller's
     * own handlers get theirs first, the ignored next, and one that ends the process last.
     */
    #[Test]
    public function the_callers_handlers_get_their_signals_before_one_that_ends_the_process(): void
    {
        // pcntl_signal() unblocks what it installs: the mask goes back too (review, core#334).
        $mask = self::mask();
        $handlers = [];
        foreach ([\SIGINT, \SIGQUIT, \SIGTERM, \SIGHUP] as $signal) {
            $handlers[$signal] = pcntl_signal_get_handler($signal);
        }
        try {
            pcntl_signal(\SIGQUIT, \SIG_DFL);
            pcntl_signal(\SIGINT, \SIG_IGN);
            pcntl_signal(\SIGTERM, static function (): void {});
            pcntl_signal(\SIGHUP, static function (): void {});
            $order = (new \ReflectionMethod(HiddenAnswerReader::class, 'replayOrder'))->invoke(null, [\SIGINT, \SIGQUIT, \SIGTERM, \SIGHUP]);
        } finally {
            foreach ($handlers as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_sigprocmask(\SIG_SETMASK, $mask);
        }

        self::assertSame([\SIGTERM, \SIGHUP, \SIGINT, \SIGQUIT], $order);
    }

    /**
     * The process's signal mask, read without changing it: blocking SIGUSR2 hands back the mask
     * before, and that mask is then set again.
     *
     * @return list<int>
     */
    private static function mask(): array
    {
        $read = [];
        pcntl_sigprocmask(\SIG_BLOCK, [\SIGUSR2], $read);
        $mask = is_array($read) ? array_values(array_filter($read, 'is_int')) : [];
        pcntl_sigprocmask(\SIG_SETMASK, $mask);
        sort($mask);

        return $mask;
    }

    /** Review, core#333: a caller's handler for another signal that throws during the give-back leaves nothing half given back. */
    #[Test]
    public function a_throwing_handler_during_the_give_back_still_leaves_every_setting_back(): void
    {
        $usr1 = pcntl_signal_get_handler(\SIGUSR1);
        $cancelled = new \LogicException('cancelled');
        pcntl_signal(\SIGUSR1, static function () use ($cancelled): void {
            throw $cancelled;
        });
        $mine = static function (): void {
        };
        pcntl_signal(\SIGINT, $mine);
        $stty = static function (string $arguments): ?string {
            if (str_starts_with($arguments, "'saved-state'")) {
                posix_kill(posix_getpid(), \SIGUSR1);
            }

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        try {
            (new HiddenAnswerReader($this->terminal("s3cret\n"), $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('an answer was returned');
        } catch (HiddenAnswerAborted $e) {
            self::assertSame('the read could not be ended cleanly.', $e->getMessage());
            self::assertSame($cancelled, $e->getPrevious());
        } finally {
            pcntl_signal(\SIGUSR1, $usr1);
        }

        self::assertSame($mine, pcntl_signal_get_handler(\SIGINT), 'the caller\'s SIGINT handler is back');
        self::assertFalse(pcntl_async_signals(), 'the caller\'s mode is back');
    }

    /** Review, core#333: a caller's handler that throws stops neither the signals after it nor the abort. */
    #[Test]
    public function a_handler_that_throws_leaves_the_rest_handed_on_and_the_read_aborted(): void
    {
        $term = pcntl_signal_get_handler(\SIGTERM);
        $seen = [];
        $cancelled = new \LogicException('cancelled by the caller');
        pcntl_signal(\SIGTERM, static function () use ($cancelled): void {
            throw $cancelled;
        });
        pcntl_signal(\SIGINT, static function (int $signal) use (&$seen): void {
            $seen[] = $signal;
        });
        $stty = static function (string $arguments): ?string {
            if ($arguments === '-echo') {
                posix_kill(posix_getpid(), \SIGTERM);
            }
            if ($arguments === '-a') {
                posix_kill(posix_getpid(), \SIGINT);
            }

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        try {
            (new HiddenAnswerReader($this->terminal(''), $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (HiddenAnswerAborted $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
            self::assertSame($cancelled, $e->getPrevious());
        } finally {
            pcntl_signal(\SIGTERM, $term);
        }

        self::assertSame([\SIGINT], $seen);
    }

    /**
     * Review, core#333: an interrupt before echo is turned off must not be followed by echo turned
     * off for good. The step after it still runs, so the terminal is restored after it, from the
     * snapshot, and only then does the signal go on.
     */
    #[Test]
    public function an_interrupt_before_echo_is_turned_off_still_ends_with_echo_back_on(): void
    {
        $seen = [];
        pcntl_signal(\SIGINT, function (int $signal) use (&$seen): void {
            $seen[] = $this->stty;
        });

        try {
            $this->reader('', interruptOn: '-echo')->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        }
        // No dispatch here: the reader hands the signal over before it throws (review, core#333).

        // verify:accept-test-change the same order with the drain added before the restore (tk-hidden-answer-drain-input-on-interrupt): the saved settings still come back last, and the handler still runs after them
        self::assertSame(['-g', '-echo', '-a', '-icanon min 0 time 0', "'saved-state' 2>/dev/null || stty sane"], $this->stty, 'restored last, after every step that changed it');
        self::assertSame([['-g', '-echo', '-a', '-icanon min 0 time 0', "'saved-state' 2>/dev/null || stty sane"]], $seen, 'the caller\'s handler ran once, after the restore');
    }

    /** Review, core#333: a failure after an interrupt still sends the signal on to the caller's handler. */
    #[Test]
    public function an_interrupt_followed_by_a_failure_still_reaches_the_callers_handler(): void
    {
        $seen = 0;
        pcntl_signal(\SIGINT, static function () use (&$seen): void {
            ++$seen;
        });

        try {
            // Interrupted at the echo check, which then fails: echo was not off.
            $this->reader('', 'echo icanon', interruptOn: '-a')->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
            self::assertSame('the terminal did not turn echo off, so the answer is not read.', $e->getPrevious()?->getMessage());
        }
        // No dispatch here: the reader hands the signal over before it throws (review, core#333).

        self::assertSame(1, $seen);
    }

    /**
     * Review, core#333: on a terminal that hands over a partial line, an interrupt after a byte is
     * acted on at once, not when an Enter finally comes.
     */
    #[Test]
    public function an_interrupt_after_a_partial_line_gives_up_without_waiting_for_the_enter(): void
    {
        $seen = 0;
        pcntl_signal(\SIGINT, static function () use (&$seen): void {
            ++$seen;
        });
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        fwrite($pair[1], 'x');
        $parent = posix_getpid();
        $child = pcntl_fork();
        if ($child === -1) {
            self::fail('could not fork the interrupting process');
        }
        if ($child === 0) {
            usleep(300_000);
            posix_kill($parent, \SIGINT);
            usleep(2_000_000);
            fwrite($pair[1], "\n"); // the Enter a blocking line read would wait for
            posix_kill(posix_getpid(), \SIGKILL);
        }
        $reader = new HiddenAnswerReader($pair[0], fn (string $arguments): ?string => match ($arguments) {
            '-g' => "saved-state\n",
            '-a' => self::ECHO_OFF,
            default => null,
        }, true);
        $started = microtime(true);

        try {
            $reader->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the answer was interrupted.', $e->getMessage());
        }
        $took = microtime(true) - $started;
        posix_kill($child, \SIGKILL);
        pcntl_waitpid($child, $status);

        self::assertLessThan(1.5, $took, 'given up at the interrupt, not at the Enter two seconds later');
        self::assertSame(1, $seen);
    }

    #[Test]
    public function without_pcntl_a_hidden_answer_is_refused_before_the_terminal_is_touched(): void
    {
        try {
            $this->reader("s3cret\n", signals: false)->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('a hidden answer needs the pcntl and posix extensions, so that an interrupt cannot leave the terminal without echo.', $e->getMessage());
        }
        self::assertSame([], $this->stty);
    }

    #[Test]
    public function a_terminal_that_keeps_echo_on_is_not_read(): void
    {
        $output = new BufferedOutput();
        try {
            $this->reader("s3cret\n", 'speed 38400 baud; echo -echoe echok')->read($output, 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the terminal did not turn echo off, so the answer is not read.', $e->getMessage());
        }
        self::assertSame("\n", $output->fetch(), 'not even asked');
        self::assertSame("'saved-state' 2>/dev/null || stty sane", end($this->stty));
        self::assertTrue(HiddenAnswerReader::echoIsOff(self::ECHO_OFF));
        self::assertFalse(HiddenAnswerReader::echoIsOff('-echoe echo -echonl'));
    }

    #[Test]
    public function an_answer_a_terminal_may_have_cut_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('the answer is 4095 bytes or longer, where a terminal may cut a line; give it another way.');

        $this->reader(str_repeat('a', HiddenAnswerReader::LINE_LIMIT) . "\n")->read(new BufferedOutput(), 'Token: ');
    }

    /** Review, core#333: the rest of a refused line is not left for the next question. */
    #[Test]
    public function a_refused_long_answer_is_read_to_its_end(): void
    {
        $terminal = $this->terminal(str_repeat('a', HiddenAnswerReader::LINE_LIMIT + 1) . "TAIL\nnext\n");
        $stty = static fn (string $arguments): ?string => match ($arguments) {
            '-g' => "saved-state\n",
            '-a' => self::ECHO_OFF,
            default => null,
        };
        try {
            (new HiddenAnswerReader($terminal, $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the answer is 4095 bytes or longer, where a terminal may cut a line; give it another way.', $e->getMessage());
        }

        self::assertSame('next', (new HiddenAnswerReader($terminal, $stty, true))->read(new BufferedOutput(), 'Token: '));
    }

    /** Review, core#333: QuestionHelper::disableStty() is the application's word that the terminal is not changed. */
    #[Test]
    public function an_application_that_turned_stty_off_is_asked_nothing_hidden(): void
    {
        $stty = new \ReflectionProperty(\Symfony\Component\Console\Helper\QuestionHelper::class, 'stty');
        $was = $stty->getValue();
        \Symfony\Component\Console\Helper\QuestionHelper::disableStty();
        try {
            HiddenAnswerReader::forStdin();
            self::fail('a reader was made');
        } catch (RuntimeException $e) {
            self::assertSame('the application turned terminal control off (QuestionHelper::disableStty()), so a hidden answer is not read.', $e->getMessage());
        } finally {
            $stty->setValue(null, $was);
        }
    }

    /** Review, core#333: an input closed in the middle of a line gave no answer, as one closed before it. */
    #[Test]
    public function an_input_closed_mid_line_is_no_answer(): void
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        fwrite($pair[1], 'secret');
        fclose($pair[1]);

        try {
            (new HiddenAnswerReader($pair[0], self::fakeStty(), true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (HiddenAnswerAborted $e) {
            self::assertSame('the input closed before the answer\'s line was ended.', $e->getMessage());
        }
    }

    /** Review, core#333: a terminal runner that throws while echo comes back still gives the handlers and the mode back. */
    #[Test]
    public function a_runner_that_fails_at_the_end_still_gives_the_signals_back(): void
    {
        $mine = static function (): void {
        };
        pcntl_signal(\SIGINT, $mine);
        $broken = new \LogicException('stty is gone');
        $stty = static function (string $arguments) use ($broken): ?string {
            if (str_starts_with($arguments, "'saved-state'")) {
                throw $broken;
            }

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => self::ECHO_OFF,
                default => null,
            };
        };

        try {
            (new HiddenAnswerReader($this->terminal("s3cret\n"), $stty, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (HiddenAnswerAborted $e) {
            self::assertSame('the read could not be ended cleanly.', $e->getMessage());
            self::assertSame($broken, $e->getPrevious());
        }
        self::assertSame($mine, pcntl_signal_get_handler(\SIGINT));
        self::assertFalse(pcntl_async_signals());
    }

    /** Review, core#338: a signal sent to the whole foreground group does not stop the command that gives the terminal back. */
    #[Test]
    public function a_signal_to_the_group_does_not_stop_stty(): void
    {
        $this->scratch = sys_get_temp_dir() . '/hidden-answer-' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0o700);
        file_put_contents($this->scratch . '/stty', "#!/bin/sh\nfor s in INT QUIT TERM; do kill -\$s \$\$; done\necho \"set \$*\"\n");
        chmod($this->scratch . '/stty', 0o700);
        $path = (string) getenv('PATH');
        putenv('PATH=' . $this->scratch . ':' . $path);
        try {
            $said = (new \ReflectionMethod(HiddenAnswerReader::class, 'stty'))->invoke(null, 'saved-state');
        } finally {
            putenv('PATH=' . $path);
        }

        self::assertSame("set saved-state\n", $said);
    }

    /** Review, core#333: QuestionHelper::disableStty() holds for an injected reader too, not only forStdin()'s. */
    #[Test]
    public function an_injected_reader_honours_the_stty_opt_out(): void
    {
        $stty = new \ReflectionProperty(\Symfony\Component\Console\Helper\QuestionHelper::class, 'stty');
        $was = $stty->getValue();
        $calls = [];
        \Symfony\Component\Console\Helper\QuestionHelper::disableStty();
        try {
            (new HiddenAnswerReader($this->terminal("s3cret\n"), static function (string $arguments) use (&$calls): ?string {
                $calls[] = $arguments;

                return null;
            }, true))->read(new BufferedOutput(), 'Token: ');
            self::fail('read');
        } catch (RuntimeException $e) {
            self::assertSame('the application turned terminal control off (QuestionHelper::disableStty()), so a hidden answer is not read.', $e->getMessage());
        } finally {
            $stty->setValue(null, $was);
        }
        self::assertSame([], $calls, 'the terminal was not touched');
    }

    private static function fakeStty(): \Closure
    {
        return static fn (string $arguments): ?string => match ($arguments) {
            '-g' => "saved-state\n",
            '-a' => self::ECHO_OFF,
            default => null,
        };
    }

    #[Test]
    public function unreadable_terminal_settings_refuse_the_read(): void
    {
        $this->expectExceptionMessage('the terminal settings could not be read, so echo could not be turned back on.');

        (new HiddenAnswerReader($this->terminal("s3cret\n"), static fn (string $arguments): ?string => null, true))->read(new BufferedOutput(), 'Token: ');
    }

    /** $typed null: the other end is closed with nothing typed. */
    private function reader(?string $typed, ?string $settings = self::ECHO_OFF, bool $signals = true, ?string $interruptOn = null): HiddenAnswerReader
    {
        $stty = function (string $arguments) use ($settings, $interruptOn): ?string {
            // The signal comes before the step runs, the first time it runs: an interrupt between two
            // steps (the give-back's stty runs again after a drain, tk-hidden-answer-drain-after-signal-in-restore).
            if ($arguments === $interruptOn && !in_array($arguments, $this->stty, true)) {
                posix_kill(posix_getpid(), \SIGINT);
            }
            $this->stty[] = $arguments;

            return match ($arguments) {
                '-g' => "saved-state\n",
                '-a' => $settings,
                default => null,
            };
        };

        return new HiddenAnswerReader($this->terminal($typed), $stty, $signals);
    }

    /** @return resource */
    private function terminal(?string $typed)
    {
        $pair = stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$read, $write] = $pair;
        if ($typed !== null && $typed !== '') {
            fwrite($write, $typed);
        }
        if ($typed === null) {
            fclose($write);
        } else {
            // Kept open: an empty terminal waits, as a person who has not typed yet.
            $this->keep[] = $write;
        }

        return $read;
    }

}
