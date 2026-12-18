<?php

declare(strict_types=1);

namespace Semitexa\Core\Lifecycle;

use Semitexa\Core\Attribute\WorkerState;
use Semitexa\Core\Environment;

/**
 * "This process is re-running something for inspection — nothing may leave it."
 *
 * `ai:trace replay` re-runs a recorded handler inside a transaction it always
 * rolls back, and rebinds every queue transport to a captor so a handoff never
 * reaches a broker. What it could not reach was a SYNC listener that calls an
 * external service directly: mail, a webhook, an LLM. Those ran for real, out
 * of a command whose entire promise is that nothing happens.
 *
 * The obvious fix — have the replay runner reach into each package and swap its
 * transport — is the wrong shape twice over. It puts semitexa/dev in the
 * position of knowing every outbound port in the ecosystem, and it can only
 * ask "is that package installed?" with a runtime class check, which is exactly
 * what `semitexa.explicitOptionalDependency` forbids and for good reason.
 *
 * So the flag lives HERE, in the one package every other one already requires,
 * and each outbound port consults it on the way out. The replay runner turns it
 * on and knows nothing about who honours it; a port honours it and knows
 * nothing about replay. Neither has to name the other.
 *
 * WHAT WAS STOPPED IS REPORTED, not silently dropped. A replay whose listener
 * tried to email a customer should say so — that is a finding, and swallowing
 * it would make the sandbox lie in the other direction.
 *
 * A PREVIEW process (APP_ENV=preview, tk-preview-mode-core) is inside it for its whole
 * life: isActive() reads the environment itself, so no boot path can forget to enter, and
 * no leave() can disarm it. A Cloud client's preview renders a change against seed data;
 * a mail, a webhook or a payment call it makes is recorded here and never sent.
 *
 * Process-global, like {@see \Semitexa\Core\Queue\QueueTransportRegistry}: a
 * replay owns its process. It is not coroutine-scoped and must not be used to
 * sandbox one request out of many being served concurrently.
 */
final class SandboxGuard
{
    /** The reason a preview process gives: it is inside the sandbox from start to end. */
    public const PREVIEW = 'preview';

    /**
     * A preview worker lives for days: outside any scope its ledger keeps the newest entries,
     * and droppedCount() says how many went. Inside a scope (a replay) nothing is dropped: that
     * ledger is the run's evidence (core#329).
     */
    public const LEDGER_LIMIT = 500;

    private static int $dropped = 0;

    private static bool $active = false;

    /**
     * How many scopes are open. A nested enter() must not be able to disarm the
     * sandbox when IT leaves while the outer scope is still running — that is
     * the one failure mode where the flag being wrong sends real traffic.
     */
    private static int $depth = 0;

    private static string $reason = '';

    /** @var list<array{port: string, detail: array<string, mixed>, at: string}> */
    #[WorkerState('Process-global replay sandbox ledger; a replay owns its process.')]
    private static array $withheld = [];

    /**
     * Enter the sandbox. `$reason` is shown to whoever asks why an outbound
     * call did not happen, so name the activity, not the mechanism.
     */
    public static function enter(string $reason): void
    {
        // The OUTERMOST scope owns the reason and the ledger. A nested enter()
        // neither restates why the sandbox is up nor clears what has already
        // been withheld — wiping the ledger mid-replay would lose findings the
        // outer run is about to report, silently.
        if (self::$depth === 0) {
            self::$reason = $reason;
            self::$withheld = [];
            self::$dropped = 0;
        }

        self::$depth++;
        self::$active = true;
    }

    /**
     * Leave one scope. The sandbox disarms only when the last one closes.
     *
     * Nesting is not hypothetical bookkeeping: enter() is public API in the one
     * package everything requires, and a replayed handler is free to open a
     * scope of its own. If the inner leave() cleared the flag, every outbound
     * call the still-running outer replay made afterwards would go out for
     * real — the exact thing the guard exists to prevent.
     */
    public static function leave(): void
    {
        self::$depth = max(0, self::$depth - 1);
        if (self::$depth > 0) {
            return;
        }

        self::$active = false;
        self::$reason = '';
    }

    /** Open scopes — 0 when the sandbox is down. */
    public static function depth(): int
    {
        return self::$depth;
    }

    public static function isActive(): bool
    {
        return self::$active || self::inPreview();
    }

    /** The outermost scope's reason; in a preview process outside any scope, 'preview'. */
    public static function reason(): string
    {
        if (self::$reason !== '') {
            return self::$reason;
        }

        return self::inPreview() ? self::PREVIEW : '';
    }

    /**
     * Is this a preview process (APP_ENV=preview)? Read on every call, never cached: the
     * guarantee must not depend on something having been booted or reset in order.
     */
    public static function inPreview(): bool
    {
        return strtolower(trim((string) Environment::getEnvValue('APP_ENV', ''))) === self::PREVIEW;
    }

    /**
     * A port records what it did not do.
     *
     * Called by the port itself, on the way to returning a no-op — so the
     * caller's flow is unchanged and the fact survives to the report.
     *
     * @param array<string, mixed> $detail whatever identifies the attempt;
     *        keep it small and free of payload bodies
     */
    public static function withhold(string $port, array $detail = []): void
    {
        self::$withheld[] = [
            'port' => $port,
            'detail' => $detail,
            'at' => gmdate('c'),
        ];
        if (self::$depth === 0 && count(self::$withheld) > self::LEDGER_LIMIT) {
            self::$dropped += count(self::$withheld) - self::LEDGER_LIMIT;
            self::$withheld = array_slice(self::$withheld, -self::LEDGER_LIMIT);
        }
    }

    /**
     * Everything withheld since the last {@see enter()}.
     *
     * @return list<array{port: string, detail: array<string, mixed>, at: string}>
     */
    public static function withheldCalls(): array
    {
        return self::$withheld;
    }

    /** How many of the oldest entries the ledger let go since the last enter() or reset(). */
    public static function droppedCount(): int
    {
        return self::$dropped;
    }

    /** For tests and for a worker that must not inherit another run's state. */
    public static function reset(): void
    {
        self::$active = false;
        self::$depth = 0;
        self::$reason = '';
        self::$withheld = [];
        self::$dropped = 0;
    }
}
