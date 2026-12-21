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
 *  4. an essential app, or a site that says nothing: {@see AppAccessDecision::Unmanaged};
 *  5. off: no; on: yes;
 *  6. restricted: the site's admins, and whom it is granted to, the person or one of their groups.
 *
 * The answer is the site's, not the role's: a caller keeps the ceilings it had (a member is
 * offered only what is for members, an editor only content), so a grant never lifts anyone.
 *
 * A store that cannot be read refuses everyone but the owner: a site that restricted an app
 * must not open it to all because a table was down.
 */
final readonly class AppAccessRule
{
    public function __construct(
        private ?AppAccessInterface $access = null,
    ) {
    }

    public function decide(AsApp $app, AppAccessSubject $subject, string $tenantId): AppAccessDecision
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

        try {
            $state = $this->access->siteState($app->name, $tenantId);
            if ($state !== AppSiteState::Restricted) {
                return match ($state) {
                    null => AppAccessDecision::Unmanaged,
                    AppSiteState::Off => AppAccessDecision::Refused,
                    AppSiteState::On => AppAccessDecision::Granted,
                };
            }
            if ($subject->siteAdmin) {
                return AppAccessDecision::Granted;
            }

            return $subject->accountId !== '' && $this->access->granted($app->name, $tenantId, $subject->accountId)
                ? AppAccessDecision::Granted
                : AppAccessDecision::Refused;
        } catch (\Throwable $e) {
            StaticLoggerBridge::error('tool', 'App access could not be read; the app is refused', [
                'app' => $app->name,
                'tenant' => $tenantId,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return AppAccessDecision::Refused;
        }
    }
}
