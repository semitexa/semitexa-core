<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Fixtures\ShadowDemo\Handler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowLimitedPayload;

#[AsPayloadHandler(payload: ShadowLimitedPayload::class, resource: ResourceResponse::class)]
final class ShadowLimitedHandler implements TypedHandlerInterface
{
    public function handle(ShadowLimitedPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $resource->setContent('fine');
    }
}
