<?php

declare(strict_types=1);

namespace Semitexa\Core\Redis;

use Predis\Connection\ConnectionException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\PredisException;
use Predis\TimeoutException;
use Semitexa\Core\Lifecycle\WorkerDrainSignal;
use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Per-worker fail-fast guard in front of every Redis call a pool makes.
 *
 * Without it, every request that touched Redis while Redis was down paid a full
 * connect attempt: with the container gone, getaddrinfo alone took 5 s, so every
 * page of the site answered 500 after five seconds (measured 2026-10-15). After
 * a second connection-level failure (refused, DNS, a read that timed out, a
 * socket that died) within STRIKE_SPAN_SECONDS of the first, the breaker
 * opens for `cooldownSeconds`; calls in that window
 * fail immediately with a {@see RedisUnavailableException} carrying the original
 * failure. When the window ends exactly one caller is let through as a probe;
 * the others keep failing fast until it resolves. A success closes the breaker.
 *
 * Predis 3 reports a connection-level failure with three classes where Predis 2
 * had one: a connect that failed (refused, DNS, connect timeout) is a
 * {@see StreamInitException}, a read or write that timed out is a
 * {@see TimeoutException}, and a socket that died is still a
 * {@see ConnectionException}. Each leaves the client disconnected. A catch that
 * names only ConnectionException misses the first two, which are what an outage
 * looks like.
 *
 * Errors Redis ANSWERS (a wrong type, a script error) are not outages and never
 * open it, and neither is a call the exit drain cancelled. Mirrors semitexa-orm's ConnectCircuitBreaker.
 *
 * Coroutine safety: state changes happen between yield points (the only
 * suspension is inside the Redis call itself), so two coroutines of one worker
 * cannot both claim the probe. A probe that never returns releases its claim
 * after `probeLeaseSeconds`.
 */
final class RedisCircuitBreaker
{
    /**
     * A first failure is not yet an outage. Opening on it turned one dead
     * socket into a guest session for every request of the cooldown window,
     * and every sign-in POST in it failed CSRF (consumer production,
     * 2026-11-16). A second failure within this span opens the breaker, so a
     * real outage still fails fast after its second call.
     */
    private const STRIKE_SPAN_SECONDS = 10.0;

    /** When the breaker, still closed, last saw a connection-level failure; null after a success. */
    private ?float $strikeAt = null;

    private ?PredisException $lastFailure = null;

    private float $openedAt = 0.0;

    private float $openUntil = 0.0;

    private ?float $probeStartedAt = null;

    private int $refused = 0;

    /** The current fail-fast window: doubles on every failed probe, up to the cap. */
    private float $window = 0.0;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /**
     * @param float $cooldownSeconds first fail-fast window after a failure; <= 0 disables the breaker
     * @param float $maxCooldownSeconds cap for the window, which doubles on every failed probe: a
     *                                  probe can itself cost a full DNS timeout, so a long outage
     *                                  must not charge one request every couple of seconds
     * @param (\Closure(): float)|null $clock monotonic seconds; injectable for tests
     */
    public function __construct(
        private readonly float $cooldownSeconds = 2.0,
        private readonly float $probeLeaseSeconds = 10.0,
        ?\Closure $clock = null,
        private readonly float $maxCooldownSeconds = 30.0,
    ) {
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
    }

    /**
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    public function call(\Closure $call): mixed
    {
        if ($this->cooldownSeconds <= 0.0) {
            return $call();
        }

        $isProbe = false;
        $claim = null;
        $lastFailure = $this->lastFailure;
        if ($lastFailure !== null) {
            $now = ($this->clock)();
            $probeInFlight = $this->probeStartedAt !== null
                && ($now - $this->probeStartedAt) < $this->probeLeaseSeconds;

            if ($now < $this->openUntil || $probeInFlight) {
                $this->refused++;

                throw RedisUnavailableException::from($lastFailure);
            }

            $this->probeStartedAt = $now;
            $claim = $now;
            $isProbe = true;
        }

        try {
            $result = $call();
        } catch (ConnectionException | TimeoutException | StreamInitException $e) {
            // A leaving worker cancels its parked coroutines, and a Redis read
            // cancelled mid-flight fails exactly like a lost connection. It is
            // not an outage: opened, the breaker failed the requests the drain
            // was sparing so they could answer (the 72h soak, 2026-10-19).
            // Only a call the drain actually cancelled: a real outage while a
            // spared request answers still opens it.
            if (self::cancelledByDrain($e)) {
                if ($isProbe && $this->probeStartedAt === $claim) {
                    $this->probeStartedAt = null;
                }

                throw $e;
            }
            $wasClosed = $this->lastFailure === null;
            $now = ($this->clock)();
            if ($wasClosed && ($this->strikeAt === null || $now - $this->strikeAt > self::STRIKE_SPAN_SECONDS)) {
                $this->strikeAt = $now;

                throw $e;
            }
            $this->lastFailure = $e;
            if ($wasClosed) {
                $this->window = $this->cooldownSeconds;
                $this->openUntil = $now + $this->window;
            } elseif ($isProbe) {
                $this->window = min($this->window * 2, max($this->maxCooldownSeconds, $this->cooldownSeconds));
                $this->openUntil = $now + $this->window;
            }
            // Otherwise a call that was already in flight when Redis went
            // away: it neither doubles nor extends the window — with five such
            // calls a two-second blip used to become a thirty-second outage.
            if ($isProbe && $this->probeStartedAt === $claim) {
                $this->probeStartedAt = null;
            }
            if ($wasClosed) {
                $this->openedAt = $now;
                StaticLoggerBridge::warning('redis', 'Redis unreachable; failing fast for the cooldown window.', [
                    'cooldown_seconds' => $this->cooldownSeconds,
                    'error' => $e->getMessage(),
                ]);
            }

            throw $e;
        } catch (\Throwable $e) {
            // Redis answered (or the callback itself failed): not an outage.
            if ($isProbe && $this->probeStartedAt === $claim) {
                $this->probeStartedAt = null;
            }

            throw $e;
        }

        if ($this->lastFailure !== null) {
            StaticLoggerBridge::warning('redis', 'Redis reachable again.', [
                'outage_seconds' => round(($this->clock)() - $this->openedAt, 3),
                'refused_calls' => $this->refused,
            ]);
        }
        $this->lastFailure = null;
        $this->strikeAt = null;
        $this->openUntil = 0.0;
        $this->probeStartedAt = null;
        $this->refused = 0;

        return $result;
    }

    /**
     * The call failed because the exit drain cancelled it. Two ways to tell:
     * this coroutine's own cancelled flag, and the failure saying so — a call
     * cut mid-read can surface as "Operation canceled" in a coroutine whose
     * flag reads false (measured on dev: twice in five minutes of recycles).
     * A real outage reads otherwise: refused, timed out, getaddrinfo.
     */
    public static function cancelledByDrain(?\Throwable $failure = null): bool
    {
        if (!WorkerDrainSignal::isDraining()) {
            return false;
        }
        if ($failure !== null && stripos($failure->getMessage(), 'canceled') !== false) {
            return true;
        }

        return class_exists(\Swoole\Coroutine::class, false)
            && \Swoole\Coroutine::getCid() > 0
            && \Swoole\Coroutine::isCanceled();
    }

    public function isOpen(): bool
    {
        return $this->lastFailure !== null;
    }
}
