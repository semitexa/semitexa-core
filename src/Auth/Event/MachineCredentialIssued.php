<?php

declare(strict_types=1);

namespace Semitexa\Core\Auth\Event;

use Semitexa\Core\Attribute\AsEvent;

/**
 * A machine credential was issued. With an account, it is that account's personal
 * access token: the account's security journal records it.
 *
 * Dispatched by the package that keeps credentials (semitexa/api); the one
 * that keeps accounts listens. Never carries the secret.
 */
#[AsEvent]
final readonly class MachineCredentialIssued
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
