<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Fixtures\ShadowDemo\Handler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowForbiddenPayload;

#[AsPayloadHandler(payload: ShadowForbiddenPayload::class, resource: ResourceResponse::class)]
final class ShadowForbiddenHandler implements TypedHandlerInterface
{
    public function handle(ShadowForbiddenPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        throw new \Semitexa\Core\Exception\AccessDeniedException();
    }
}
