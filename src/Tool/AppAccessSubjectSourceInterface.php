<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * A principal that says for itself who it is to the app rule ({@see AppAccessRule}).
 *
 * The door that builds the subject knows its own user model and maps a signed-in person by it.
 * A principal of another package's making is one it cannot read: a desktop that signs nobody
 * in, a service credential. Such a principal implements this, and the door believes it. A
 * principal that neither the door knows nor this names is a guest: the rule then opens only
 * what a site leaves open to everyone.
 */
interface AppAccessSubjectSourceInterface
{
    /**
     * Who this principal is when it asks for an app on $tenantId.
     *
     * @param string|null $tenantId the site asked about; '' without tenancy, null for a site that
     *        could not be resolved
     */
    public function appAccessSubject(?string $tenantId): AppAccessSubject;
}
