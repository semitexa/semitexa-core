<?php

declare(strict_types=1);

namespace Semitexa\Core\Tenant;

/**
 * Which tenants there are, and which of them are served now.
 *
 * A request resolves its tenant and refuses an inactive one. Code that takes a
 * tenant from somewhere else (a stream opened earlier, a queued message, an id
 * typed at the console) asks here. semitexa/tenancy binds it; an install without
 * a binding has no list to ask, and the asker goes on as before.
 *
 * Ids are the ones a tenant context names. The default tenant is in no list:
 * do not ask about it.
 */
interface TenantDirectoryInterface
{
    /** Whether the install knows this tenant, active or not. */
    public function exists(string $tenantId): bool;

    /** Whether this tenant is served now. False for one that does not exist. */
    public function isActive(string $tenantId): bool;
}
