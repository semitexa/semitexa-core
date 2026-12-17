<?php

declare(strict_types=1);

namespace Semitexa\Core\Auth\Event;

use Semitexa\Core\Attribute\AsEvent;

/**
 * An account's password was reset: set by someone who did not prove the old one (an operator,
 * or a reset link sent to the account's address). Dispatched by the package that owns accounts
 * (semitexa/platform-user) once the new password is saved.
 *
 * A reset is what follows a lost or leaked password, so a listener ends what the old password
 * let someone set up: semitexa/api revokes the account's personal access tokens. A password the
 * account changes itself, knowing the old one, is not a reset and dispatches nothing.
 */
#[AsEvent]
final readonly class UserPasswordReset
{
    public function __construct(
        public string $userId,
        public ?string $tenantId = null,
    ) {}
}
