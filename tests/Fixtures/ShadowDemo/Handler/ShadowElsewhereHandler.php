<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Fixtures\ShadowDemo\Handler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowElsewherePayload;

#[AsPayloadHandler(payload: ShadowElsewherePayload::class, resource: ResourceResponse::class)]
final class ShadowElsewhereHandler implements TypedHandlerInterface
{
    public function handle(ShadowElsewherePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $resource->setContent('elsewhere');
    }
}
