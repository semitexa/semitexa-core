<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * Who asks for an app, as the rule needs it ({@see AppAccessRule}): core knows no user model, so
 * the caller says what its own model means here.
 */
final readonly class AppAccessSubject
{
    /**
     * @param string $accountId the account grants name; '' for none (a guest, a site credential)
     * @param bool $owner the install's owner: every app on every site, whatever a site says
     * @param bool $siteAdmin an admin of the site asked about: every app the site has on
     */
    public function __construct(
        public string $accountId,
        public bool $owner = false,
        public bool $siteAdmin = false,
    ) {
    }

    public static function guest(): self
    {
        return new self('');
    }
}
