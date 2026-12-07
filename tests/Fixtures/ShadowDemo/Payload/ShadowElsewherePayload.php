<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload;

use Semitexa\Core\Attribute\AsPublicPayload;
use Semitexa\Core\Attribute\ServedOnShadowHosts;
use Semitexa\Core\Http\Response\ResourceResponse;

#[AsPublicPayload(path: self::PATH, methods: ['GET'], responseWith: ResourceResponse::class)]
#[ServedOnShadowHosts(hosts: ['other.example'])]
final class ShadowElsewherePayload
{
    public const PATH = '/core-fixture/shadow/elsewhere';
}
