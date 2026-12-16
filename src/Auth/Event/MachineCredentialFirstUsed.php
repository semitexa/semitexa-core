<?php

declare(strict_types=1);

namespace Semitexa\Core\Auth\Event;

use Semitexa\Core\Attribute\AsEvent;

/**
 * A machine credential authenticated a request for the first time. With an
 * account, its journal says the token is in use: a token the account does not
 * remember using is one somebody else holds.
 *
 * Dispatched by the package that keeps credentials (semitexa/api); the one
 * that keeps accounts listens. Never carries the secret.
 */
#[AsEvent]
final readonly class MachineCredentialFirstUsed
{
    public function __construct(
        public string $credentialId,
        /** The account it acts as; null for a credential that acts as nobody. */
        public ?string $accountId,
        public ?string $tenantId,
        /** The name it was given, as the account listing shows it. */
        public string $name,
    ) {}
}
