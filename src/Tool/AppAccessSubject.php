<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * Who asks for an app, as the rule needs it ({@see AppAccessRule}): core knows no user model, so
 * the caller says what its own model means here, through one of the named constructors.
 *
 * Being a site's admin is bound to that site: a subject built as the admin of site A is an
 * ordinary account when the rule is asked about site B (review, Fable).
 */
final readonly class AppAccessSubject
{
    /**
     * @param string $accountId the account grants name; '' for none (a guest, a site credential)
     * @param bool $owner the install's owner: every app on every site, whatever a site says
     * @param string|null $adminOf the site ('' without tenancy) this subject administers: every app
     *        that site has on; null for none
     */
    private function __construct(
        public string $accountId,
        public bool $owner,
        public ?string $adminOf,
    ) {
    }

    /** A signed-in account that is neither the owner nor an admin of the site asked about. */
    public static function account(string $accountId): self
    {
        return new self($accountId, false, null);
    }

    /** The install's owner. */
    public static function owner(string $accountId): self
    {
        return new self($accountId, true, null);
    }

    /** An admin of site $tenantId ('' without tenancy), an ordinary account on any other site. */
    public static function adminOf(string $accountId, string $tenantId): self
    {
        return new self($accountId, false, $tenantId);
    }

    /** A credential of site $tenantId that is no person (an MCP service credential): the site itself. */
    public static function siteCredential(string $tenantId): self
    {
        return new self('', false, $tenantId);
    }

    /** Nobody signed in. */
    public static function guest(): self
    {
        return new self('', false, null);
    }

    /** Whether this subject administers $tenantId. */
    public function administers(?string $tenantId): bool
    {
        return $tenantId !== null && $this->adminOf === $tenantId;
    }
}
