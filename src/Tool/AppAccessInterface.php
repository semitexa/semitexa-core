<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * Where an install keeps what each site says about its apps, and to whom they are granted.
 * semitexa/platform-user keeps it; an install without one has no binding, and every app is
 * {@see AppAccessDecision::Unmanaged} there.
 *
 * Both reads are for one request: an implementation may remember an answer for the request, never
 * across requests, so a revoke is seen on the next one.
 */
interface AppAccessInterface
{
    /** What site $tenantId ('' in an install without tenancy) says about $app (an #[AsApp] name); null for nothing. */
    public function siteState(string $app, string $tenantId): ?AppSiteState;

    /** Whether $app is granted on $tenantId to $accountId, or to a group they are in on that site. */
    public function granted(string $app, string $tenantId, string $accountId): bool;
}
