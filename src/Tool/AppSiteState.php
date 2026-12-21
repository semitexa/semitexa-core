<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * What a site says about one app: what its owner chose in the place an install keeps it
 * ({@see AppAccessInterface}). A site that says nothing keeps the module rule it had before
 * ({@see ToolTenantScope}); that is no state at all, not one of these.
 */
enum AppSiteState: string
{
    /** Not on this site: nobody but the install's owner opens it. Its data is kept. */
    case Off = 'off';
    /** On for everyone of this site whose role opens it. */
    case On = 'on';
    /** On for the site's admins and for whom it is granted to, a person or one of their groups. */
    case Restricted = 'restricted';
}
