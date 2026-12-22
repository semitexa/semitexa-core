<?php

declare(strict_types=1);

namespace Semitexa\Core\Tool;

use Attribute;

/**
 * Says which app a payload, a tool or a skill belongs to, so a site that turns the app off or
 * restricts it turns that piece off with it ({@see AppCatalog::appOf()}).
 *
 * Needed where the route does not start with the app's entry path: /os/notes for the Notes app
 * at /os/app/notes. A route under the entry path belongs to the app without it.
 *
 * `#[PartOfApp(null)]` says the class is part of no app, whatever its route: an image of a
 * published page served under /os/app/cms, which readers load when the Content app is off too.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class PartOfApp
{
    /** @param class-string|null $app the class that carries the app's #[AsApp]; null for no app */
    public function __construct(
        public ?string $app,
    ) {
    }
}
