<?php

declare(strict_types=1);

namespace Semitexa\Core\Auth\Event;

use Semitexa\Core\Attribute\AsEvent;

/**
 * An account is switched off, and what it was given ends with it for good. Dispatched by the
 * package that owns accounts (semitexa/platform-user) twice: right after the account is switched
 * off, and again before it is let back in, for whatever an earlier attempt left behind.
 *
 * A listener ends what its package keeps for the account, and may find nothing left to end:
 * semitexa/api revokes the account's access tokens and connected agents, which being let in
 * again does not bring back. One that cannot throws, and an account being let in then stays off.
 * That holds for a listener declared with {@see \Semitexa\Core\Event\EventExecution::Sync}: in a
 * request any other one runs after the account was let in, too late to keep it off.
 */
#[AsEvent]
final readonly class UserDisabled
{
    public function __construct(
        public string $userId,
        public ?string $tenantId = null,
    ) {}
}
