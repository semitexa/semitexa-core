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
 *
 * Accessors and defaults, not readonly properties: a Queued listener receives
 * the event rebuilt by PayloadSerializer, which reads get*() and writes set*()
 * on an instance made without arguments.
 */
#[AsEvent]
final class MachineCredentialFirstUsed
{
    public function __construct(
        private string $credentialId = '',
        /** The account it acts as; null for a credential that acts as nobody. */
        private ?string $accountId = null,
        private ?string $tenantId = null,
        /** The name it was given, as the account listing shows it. */
        private string $name = '',
    ) {}

    public function getCredentialId(): string
    {
        return $this->credentialId;
    }

    public function setCredentialId(string $credentialId): void
    {
        $this->credentialId = $credentialId;
    }

    public function getAccountId(): ?string
    {
        return $this->accountId;
    }

    public function setAccountId(?string $accountId): void
    {
        $this->accountId = $accountId;
    }

    public function getTenantId(): ?string
    {
        return $this->tenantId;
    }

    public function setTenantId(?string $tenantId): void
    {
        $this->tenantId = $tenantId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }
}
