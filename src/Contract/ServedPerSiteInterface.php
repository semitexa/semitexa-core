<?php

declare(strict_types=1);

namespace Semitexa\Core\Contract;

/**
 * A payload whose route is there on some sites and not on others.
 *
 * One app may answer for several sites, and a route belongs to all of them. A payload that implements
 * this is asked when the route is looked up: where it says no, the site has no such route, and the
 * answer is the 404 of a path nobody declared, for every method and before anybody signs in. So a site
 * without the door does not show that another one has it.
 *
 * A payload that overrides another's route takes its place on every site: where this says no, there is
 * no route, and the overridden one does not come back.
 *
 * Asked on every request to the path: read a setting, not a database.
 *
 * @api
 */
interface ServedPerSiteInterface
{
    /** @param string $tenantId the site's tenant; `default` for the root site and in an install without tenancy */
    public static function isServedOn(string $tenantId): bool;
}
