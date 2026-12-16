<?php

declare(strict_types=1);

namespace Semitexa\Core\Auth;

/**
 * A caller that is not a person but acts as one account: a personal access
 * token an account issued for its own agent.
 *
 * The caller stays what it is (a service subject, never a signed-in user, so
 * it gains no session and none of a session's powers); this only names the
 * account whose data it may read and write. Code that scopes rows by owner
 * binds this id, never the credential's own: the credential's id matched
 * against an owner column would read nothing, or stamp rows with a stranger.
 */
interface ActsForAccountInterface
{
    /** The account this caller acts as, or null for a caller that acts as nobody. */
    public function actingAccountId(): ?string;
}
