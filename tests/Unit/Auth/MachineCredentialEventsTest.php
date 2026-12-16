<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Auth\Event\MachineCredentialFirstUsed;
use Semitexa\Core\Auth\Event\MachineCredentialIssued;
use Semitexa\Core\Auth\Event\MachineCredentialRevoked;
use Semitexa\Core\Support\PayloadSerializer;

/**
 * A Queued listener receives the event rebuilt from its payload on an
 * instance made without arguments: every field has to come back (review,
 * semitexa-core#326).
 */
final class MachineCredentialEventsTest extends TestCase
{
    #[Test]
    public function each_event_comes_back_whole_from_its_queued_payload(): void
    {
        foreach ([MachineCredentialIssued::class, MachineCredentialRevoked::class, MachineCredentialFirstUsed::class] as $class) {
            $sent = new $class('cred-1', 'acct-7', 'museum', 'My laptop agent');
            $payload = PayloadSerializer::toArray($sent);

            self::assertSame(['credentialId' => 'cred-1', 'accountId' => 'acct-7', 'tenantId' => 'museum', 'name' => 'My laptop agent'], $payload, $class);

            $rebuilt = PayloadSerializer::hydrate(new $class(), $payload);
            self::assertInstanceOf($class, $rebuilt);
            self::assertSame(
                ['cred-1', 'acct-7', 'museum', 'My laptop agent'],
                [$rebuilt->getCredentialId(), $rebuilt->getAccountId(), $rebuilt->getTenantId(), $rebuilt->getName()],
                $class,
            );
        }
    }

    #[Test]
    public function a_credential_that_acts_as_nobody_keeps_its_nulls(): void
    {
        $payload = PayloadSerializer::toArray(new MachineCredentialRevoked('cred-2', null, null, 'deploy bot'));
        // The nulls are in the payload, not left out (review, semitexa-core#326).
        self::assertSame(['credentialId' => 'cred-2', 'accountId' => null, 'tenantId' => null, 'name' => 'deploy bot'], $payload);

        // And they replace what an instance held, not only fill an empty one.
        $rebuilt = PayloadSerializer::hydrate(new MachineCredentialRevoked('x', 'acct-9', 'clinic', 'old'), $payload);

        self::assertInstanceOf(MachineCredentialRevoked::class, $rebuilt);
        self::assertSame(['cred-2', null, null, 'deploy bot'], [$rebuilt->getCredentialId(), $rebuilt->getAccountId(), $rebuilt->getTenantId(), $rebuilt->getName()]);
    }
}
