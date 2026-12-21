<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

/**
 * The site's answer about one app for one person ({@see AppAccessRule}).
 *
 * None of these lifts a role's ceiling: a member is still offered only what is for members, an
 * editor only content. A caller asks the rule first and keeps every check it made before.
 */
enum AppAccessDecision
{
    /** The site lets this person have the app: open it, whatever the module rule says. */
    case Granted;
    /** The site does not: refuse it, whatever the module rule says. */
    case Refused;
    /** The site says nothing about this app: decide as before, by the module rule. */
    case Unmanaged;

    /** Whether the app may be opened, given what the module rule said for a site that says nothing. */
    public function opens(bool $moduleRule): bool
    {
        return match ($this) {
            self::Granted => true,
            self::Refused => false,
            self::Unmanaged => $moduleRule,
        };
    }
}
