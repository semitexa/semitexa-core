<?php

declare(strict_types=1);

namespace Semitexa\Core\Attribute;

use Attribute;

/**
 * The route answers on shadow hosts (SHADOW_HOSTS): on such a host every
 * route that does not carry this attribute is a plain 404, framework routes
 * included (tk-shadow-host-gate). With hosts named, only on those of the
 * shadow hosts; with none, on all of them. On every other host the route
 * behaves as it always did.
 *
 * A shadow host serves its routes without a session: no session or CSRF
 * cookie is read or written there, so an opted-in route must not need one.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class ServedOnShadowHosts
{
    /** @param list<string> $hosts */
    public function __construct(
        public array $hosts = [],
    ) {
    }
}
