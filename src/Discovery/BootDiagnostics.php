<?php

declare(strict_types=1);

namespace Semitexa\Core\Discovery;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Log\StaticLoggerBridge;

final class BootDiagnostics
{
    /** Do not emit any boot diagnostic output (strict-mode exceptions still throw). */
    public const VERBOSITY_SILENT = 0;

    /** Default. Emit a compact one-line summary plus per-component counts when warnings occur. */
    public const VERBOSITY_SUMMARY = 1;

    /** Legacy behavior — emit every warning on its own line. Controlled by -v / --verbose / BOOT_VERBOSE=1. */
    public const VERBOSITY_VERBOSE = 2;

    #[WorkerState('Boot-time diagnostics collector, restarted by each container build.')]
    private static ?self $current = null;

    /** @var list<BootWarning> */
    private array $warnings = [];

    /** @var array<string, true> their messages, so that one more is not compared with each of them */
    private array $said = [];

    private int $verbosity = self::VERBOSITY_SUMMARY;

    /** Whether {@see finalize()} has made its report: nobody prints the list after that. */
    private bool $reported = false;

    public static function begin(): self
    {
        self::$current = new self();
        self::$current->verbosity = self::detectVerbosity();
        return self::$current;
    }

    public static function current(): self
    {
        return self::$current ?? self::begin();
    }

    public function skip(string $component, string $message, ?\Throwable $cause = null): void
    {
        $this->add(new BootWarning(BootSeverity::Skip, $component, $message, $cause));
    }

    /** One the start has said already, of any kind, is not said again. */
    public function skipOnce(string $component, string $message): void
    {
        if (!isset($this->said[$message])) {
            $this->skip($component, $message);
        }
    }

    public function invalidUsage(string $component, string $message, ?\Throwable $cause = null): void
    {
        $this->add(new BootWarning(BootSeverity::InvalidUsage, $component, $message, $cause));
    }

    public function fatal(string $component, string $message, ?\Throwable $cause = null): never
    {
        throw new BootException("[{$component}] {$message}", $cause);
    }

    private function add(BootWarning $warning): void
    {
        $this->warnings[] = $warning;
        $this->said[$warning->message] = true;
        if ($this->reported) {
            $this->sayNow($warning);
        }
    }

    /**
     * What is found after the report, as a worker starts or a service is first used: a tenant layer
     * that failed, webhooks with no protection from a replay. Kept with the rest, it was said to
     * nobody. A skip is said only to who asked for every warning, as in the report. A log that
     * fails is no reason to fail what runs by now: a request, or a worker as it starts.
     */
    private function sayNow(BootWarning $warning): void
    {
        $line = "[{$warning->component}] {$warning->message}";
        if ($warning->severity === BootSeverity::InvalidUsage && $this->verbosity !== self::VERBOSITY_SILENT) {
            try {
                StaticLoggerBridge::warning('boot', $line, $warning->cause === null ? [] : ['exception' => $warning->cause::class]);
            } catch (\Throwable $e) {
                error_log(sprintf('[%s]%s (not in the log, which failed: %s: %s)', $warning->severity->value, $line, $e::class, $e->getMessage()));
            }
        } elseif ($this->verbosity === self::VERBOSITY_VERBOSE) {
            error_log("[{$warning->severity->value}]{$line}");
        }
    }

    public function setVerbosity(int $level): void
    {
        $this->verbosity = $level;
    }

    public function getVerbosity(): int
    {
        return $this->verbosity;
    }

    /**
     * Call after build completes. Emits boot diagnostics according to the current verbosity.
     *
     * Verbosity modes:
     *   - SILENT: no output (strict-mode exceptions still throw).
     *   - SUMMARY (default): one-line summary plus per-component counts when warnings > 0.
     *   - VERBOSE: every warning on its own line (legacy behavior).
     *
     * In strict mode, InvalidUsage warnings become fatal regardless of verbosity; the thrown
     * BootException always carries the full detail summary (independent of verbosity).
     *
     * A warning added after this call is said at once ({@see sayNow()}), in strict mode too: by
     * then a request may be running, and it is not the one to fail.
     */
    public function finalize(bool $strict = false): void
    {
        $this->reported = true;
        if ($this->warnings === []) {
            return;
        }

        $skips = array_filter($this->warnings, fn(BootWarning $w) => $w->severity === BootSeverity::Skip);
        $invalid = array_filter($this->warnings, fn(BootWarning $w) => $w->severity === BootSeverity::InvalidUsage);

        // Full-detail summary shared by strict-mode exception and VERBOSE output.
        $fullSummary = sprintf(
            "Boot completed: %d skip(s), %d invalid usage(s)\n",
            count($skips),
            count($invalid),
        );
        foreach ($this->warnings as $w) {
            $fullSummary .= sprintf("  [%s][%s] %s\n", $w->severity->value, $w->component, $w->message);
        }

        if ($strict && $invalid !== []) {
            throw new BootException($fullSummary);
        }

        if ($this->verbosity === self::VERBOSITY_SILENT) {
            return;
        }

        if ($this->verbosity === self::VERBOSITY_VERBOSE) {
            error_log($fullSummary);
            return;
        }

        // VERBOSITY_SUMMARY — compact, grouped overview.
        $byComponent = [];
        foreach ($this->warnings as $w) {
            $key = sprintf('[%s][%s]', $w->severity->value, $w->component);
            $byComponent[$key] = ($byComponent[$key] ?? 0) + 1;
        }
        $lines = [sprintf(
            "Boot completed: %d skip(s), %d invalid usage(s) — run with -v or BOOT_VERBOSE=1 for details",
            count($skips),
            count($invalid),
        )];
        foreach ($byComponent as $label => $count) {
            $lines[] = "  {$label}: {$count}";
        }
        error_log(implode("\n", $lines) . "\n");
    }

    /** @return list<BootWarning> */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    /**
     * Pick a sensible default verbosity from the environment.
     *
     * Resolution order:
     *   1. BOOT_VERBOSE env var (Swoole/FPM/CLI-safe, process-level, always honored)
     *   2. CLI argv flags (-v / --verbose / -q / --quiet) — checked only when argv
     *      is actually available and looks like CLI invocation args
     *   3. PHPUnit / APP_ENV=test → SILENT (test runs stay clean by default; assertion
     *      failures + strict mode still surface real issues)
     *   4. SUMMARY (safe default)
     *
     * Swoole note: BootDiagnostics::begin() runs during ContainerBootstrapper::build(),
     * which happens at master-process boot BEFORE workers fork and BEFORE any HTTP
     * request handling. At that point $_SERVER['argv'] holds the `php server.php …`
     * invocation args. In worker coroutines a framework may overwrite $_SERVER with
     * per-request values; the checks below are defensive so re-entry from that
     * context falls back to SUMMARY (safe) rather than mis-detecting.
     *
     * For HTTP/Swoole deployments, prefer BOOT_VERBOSE=1 in the env — it is the
     * only mechanism that works identically in the CLI, the Swoole master and
     * its workers.
     */
    private static function detectVerbosity(): int
    {
        $env = getenv('BOOT_VERBOSE');
        if ($env !== false) {
            $value = strtolower(trim((string) $env));
            if (in_array($value, ['1', 'true', 'yes', 'on', 'verbose'], true)) {
                return self::VERBOSITY_VERBOSE;
            }
            if (in_array($value, ['0', 'false', 'no', 'off', 'silent'], true)) {
                return self::VERBOSITY_SILENT;
            }
        }

        // Prefer $_SERVER['argv'] but fall back to $GLOBALS['argv'] — Swoole
        // workers may reset $_SERVER per request while $GLOBALS['argv'] remains
        // the process-level CLI argv inherited from master across fork.
        $argv = null;
        if (isset($_SERVER['argv']) && is_array($_SERVER['argv'])) {
            $argv = $_SERVER['argv'];
        } elseif (isset($GLOBALS['argv']) && is_array($GLOBALS['argv'])) {
            $argv = $GLOBALS['argv'];
        }
        if ($argv !== null) {
            foreach ($argv as $arg) {
                if (!is_string($arg)) {
                    continue;
                }
                if (in_array($arg, ['-v', '-vv', '-vvv', '--verbose'], true)) {
                    return self::VERBOSITY_VERBOSE;
                }
                if (in_array($arg, ['-q', '--quiet', '--silent'], true)) {
                    return self::VERBOSITY_SILENT;
                }
            }
        }

        return self::testDefault() ?? self::VERBOSITY_SUMMARY;
    }

    /**
     * Detect a PHPUnit / test-environment context.
     *
     * Returns SILENT when:
     *   - PHPUnit's TestCase is loaded (the runner has booted its classes), OR
     *   - APP_ENV=test (explicit signal from docker-compose.test.yml or CI).
     *
     * Returns null when no signal is detected, letting the caller fall back to
     * its own default.
     */
    private static function testDefault(): ?int
    {
        if (class_exists(\PHPUnit\Framework\TestCase::class, false)) {
            return self::VERBOSITY_SILENT;
        }
        $appEnv = getenv('APP_ENV');
        if (is_string($appEnv) && strtolower(trim($appEnv)) === 'test') {
            return self::VERBOSITY_SILENT;
        }
        return null;
    }
}
