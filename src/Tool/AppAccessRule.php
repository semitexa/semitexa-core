<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * The one answer to "may this person open this app on this site", asked by every door an app
 * has: the launcher and the assistant, the app's own routes, its MCP tools.
 *
 * In this order:
 *  1. an app not allowed in this install: nobody;
 *  2. an app for the operator only: the owner only, and no site manages it;
 *  3. the owner: yes, on every site, whatever a site says;
 *  4. an essential app, or an install that keeps no app access: {@see AppAccessDecision::Unmanaged};
 *  5. no site known (a tenancy install whose request lost its site): no;
 *  6. a site that says nothing: Unmanaged; off: no; on: yes;
 *  7. restricted: the site's admins and credentials, and whom it is granted to, the person or one
 *     of their groups.
 *
 * $tenantId is the site asked about: '' in an install without tenancy, null when a tenancy install
 * could not tell which site the request is for. A caller never passes '' for a lost site: that is
 * the single site's state, and reading it there would open what a site turned off.
 *
 * The answer is the site's, not the role's: a caller keeps the ceilings it had (a member is
 * offered only what is for members, an editor only content), so a grant never lifts anyone.
 *
 * A store that cannot be read never opens more than it would have: a failed read of the site's
 * state refuses everyone but the owner; a failed read of the grants refuses the accounts that
 * needed one, while the site's admins and credentials still open a restricted app, as they do
 * without a grant. A site that restricted an app must not open it to all because a table was down.
 */
final readonly class AppAccessRule
{
    public function __construct(
        private ?AppAccessInterface $access = null,
    ) {
    }

    public function decide(AsApp $app, AppAccessSubject $subject, ?string $tenantId): AppAccessDecision
    {
        if (!$app->resolvedAllowed) {
            return AppAccessDecision::Refused;
        }
        if ($app->operatorOnly) {
            return $subject->owner ? AppAccessDecision::Granted : AppAccessDecision::Refused;
        }
        if ($subject->owner) {
            return AppAccessDecision::Granted;
        }
        if ($app->essential || $this->access === null) {
            return AppAccessDecision::Unmanaged;
        }
        if ($tenantId === null) {
            return AppAccessDecision::Refused;
        }

        try {
            $state = $this->access->siteState($app->name, $tenantId);
            if ($state !== AppSiteState::Restricted) {
                return self::fromState($state);
            }
            if ($subject->administers($tenantId)) {
                return AppAccessDecision::Granted;
            }

            return $subject->accountId !== '' && $this->access->granted($app->name, $tenantId, $subject->accountId)
                ? AppAccessDecision::Granted
                : AppAccessDecision::Refused;
        } catch (\Throwable $e) {
            return self::unreadable($app, $tenantId, $e);
        }
    }

    /**
     * What site $tenantId says about $app for nobody in particular: whether the app is there at
     * all, for a listing that has no person (a tenant's skill manifest). Restricted is there; who
     * of the site opens it is {@see decide()}'s, asked per person.
     */
    public function decideForSite(AsApp $app, ?string $tenantId): AppAccessDecision
    {
        if (!$app->resolvedAllowed || $app->operatorOnly) {
            return AppAccessDecision::Refused;
        }
        if ($app->essential || $this->access === null) {
            return AppAccessDecision::Unmanaged;
        }
        if ($tenantId === null) {
            return AppAccessDecision::Refused;
        }

        try {
            $state = $this->access->siteState($app->name, $tenantId);

            return $state === AppSiteState::Restricted ? AppAccessDecision::Granted : self::fromState($state);
        } catch (\Throwable $e) {
            return self::unreadable($app, $tenantId, $e);
        }
    }

    private static function fromState(?AppSiteState $state): AppAccessDecision
    {
        return match ($state) {
            null => AppAccessDecision::Unmanaged,
            AppSiteState::Off => AppAccessDecision::Refused,
            AppSiteState::On, AppSiteState::Restricted => AppAccessDecision::Granted,
        };
    }

    private static function unreadable(AsApp $app, string $tenantId, \Throwable $e): AppAccessDecision
    {
        try {
            StaticLoggerBridge::error('tool', 'App access could not be read; the app is refused', [
                'app' => $app->name,
                'tenant' => $tenantId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        } catch (\Throwable) {
            // A logger that fails too must not turn the refusal into an error (review, core#337).
        }

        return AppAccessDecision::Refused;
    }
}
