<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Session;

use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Session\SessionStoreFullException;

/** A handler that only reads and writes, as one a project may bring of its own. */
final class InMemorySessionHandler implements SessionHandlerInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $store = [];

    /** @var array<string, int> the lifetime of the last write, by session id */
    public array $lifetimes = [];

    /** Whether a write of an id the store does not hold finds it full. */
    public bool $full = false;

    public function read(string $sessionId): array
    {
        return $this->store[$sessionId] ?? [];
    }

    public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void
    {
        if ($this->full && !isset($this->store[$sessionId])) {
            throw new SessionStoreFullException('full');
        }
        $this->store[$sessionId] = $data;
        $this->lifetimes[$sessionId] = $lifetimeSeconds;
    }

    public function destroy(string $sessionId): void
    {
        unset($this->store[$sessionId]);
    }
}
