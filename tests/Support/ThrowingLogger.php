<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Support;

use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;

/** A logger whose every call fails, as a full disk makes it: what a caller does when reporting fails too. */
final class ThrowingLogger implements LoggerInterface
{
    /**
     * Runs $test with this logger installed, then puts back the one that was there (none included).
     *
     * @template T
     * @param callable(): T $test
     * @return T
     */
    public static function during(callable $test): mixed
    {
        $before = StaticState::snapshot(StaticLoggerBridge::class);
        StaticLoggerBridge::set(new self());
        try {
            return $test();
        } finally {
            StaticState::restore($before);
        }
    }

    public function error(string $message, array $context = []): void
    {
        $this->fail();
    }

    public function critical(string $message, array $context = []): void
    {
        $this->fail();
    }

    public function warning(string $message, array $context = []): void
    {
        $this->fail();
    }

    public function info(string $message, array $context = []): void
    {
        $this->fail();
    }

    public function notice(string $message, array $context = []): void
    {
        $this->fail();
    }

    public function debug(string $message, array $context = []): void
    {
        $this->fail();
    }

    private function fail(): never
    {
        throw new \RuntimeException('the log is full');
    }
}
