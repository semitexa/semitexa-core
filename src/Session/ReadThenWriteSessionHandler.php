<?php

declare(strict_types=1);

namespace Semitexa\Core\Session;

/**
 * Gives a handler that only reads and writes the calls Session::save() needs
 * for an id a browser holds, each as a read and then a write. What another
 * request stores between the two is written over.
 *
 * Neither store of the framework needs this: Redis and the Swoole table have
 * each call as one step of their own.
 *
 * @internal
 */
final class ReadThenWriteSessionHandler implements HeldSessionWriterInterface
{
    public function __construct(private readonly SessionHandlerInterface $handler)
    {
    }

    public function replaceIfSame(string $sessionId, array $expected, array $data, int $lifetimeSeconds): ?array
    {
        $held = $this->handler->read($sessionId);
        if ($held === [] || !self::same($held, $expected)) {
            return $held;
        }
        $this->handler->write($sessionId, $data, $lifetimeSeconds);

        return null;
    }

    public function prolongIfHeld(string $sessionId, int $lifetimeSeconds, array $unless): bool
    {
        $held = $this->handler->read($sessionId);
        if ($held === [] || self::same($held, $unless)) {
            return false;
        }
        $this->handler->write($sessionId, $held, $lifetimeSeconds);

        return true;
    }

    /**
     * A handler may give objects (one that stores with serialize()), and those
     * of two reads are never identical.
     *
     * @param array<string, mixed> $held
     * @param array<string, mixed> $other
     */
    private static function same(array $held, array $other): bool
    {
        return $held === $other || serialize($held) === serialize($other);
    }

    public function read(string $sessionId): array
    {
        return $this->handler->read($sessionId);
    }

    public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void
    {
        $this->handler->write($sessionId, $data, $lifetimeSeconds);
    }

    public function destroy(string $sessionId): void
    {
        $this->handler->destroy($sessionId);
    }
}
