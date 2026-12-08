<?php

declare(strict_types=1);

namespace Semitexa\Core\Server;

use Semitexa\Core\Environment;

/**
 * How many shadow-host requests one worker serves at once
 * (tk-shadow-concurrency-cap): SHADOW_MAX_CONCURRENT per worker, unset or 0
 * for no cap. Past it a shadow request is the neutral 503 with Retry-After,
 * so a flood on the public hosts leaves the worker's other coroutines, and
 * the console's requests, room to run. Requests to other hosts are not
 * counted and never refused here.
 *
 * Counted per worker process: its coroutines share the count, workers do not.
 * A static file leaves the count as soon as Swoole's sendfile() has it (the
 * reactor sends it, no coroutine waits): the cap holds the coroutines that
 * run routes, which is what the console competes for.
 */
final class ShadowCapacity
{
    private static int $inFlight = 0;

    /** Take a place; false when the worker already serves its cap. */
    public static function enter(): bool
    {
        $cap = self::cap();
        if ($cap > 0 && self::$inFlight >= $cap) {
            return false;
        }
        self::$inFlight++;

        return true;
    }

    /** Give back a place taken by enter(). */
    public static function leave(): void
    {
        if (self::$inFlight > 0) {
            self::$inFlight--;
        }
    }

    public static function inFlight(): int
    {
        return self::$inFlight;
    }

    /** SHADOW_MAX_CONCURRENT: a whole positive number, anything else is no cap. */
    public static function cap(): int
    {
        $raw = trim((string) (Environment::getEnvValue('SHADOW_MAX_CONCURRENT') ?? ''));

        return preg_match('/^[1-9][0-9]{0,6}$/', $raw) === 1 ? (int) $raw : 0;
    }
}
