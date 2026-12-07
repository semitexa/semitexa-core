<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\RateLimit;
use Semitexa\Core\Attribute\ServedOnShadowHosts;
use Semitexa\Core\Http\Response\ResourceResponse;

#[AsPublicPayload(path: self::PATH, methods: ['GET'], responseWith: ResourceResponse::class)]
#[ServedOnShadowHosts]
#[RateLimit(1, 60)]
final class ShadowLimitedPayload
{
    public const PATH = '/core-fixture/shadow/limited';
}
