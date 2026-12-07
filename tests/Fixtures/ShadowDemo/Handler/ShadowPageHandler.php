<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Fixtures\ShadowDemo\Handler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowPagePayload;

#[AsPayloadHandler(payload: ShadowPagePayload::class, resource: ResourceResponse::class)]
final class ShadowPageHandler implements TypedHandlerInterface
{
    public function handle(ShadowPagePayload $payload, ResourceResponse $resource): ResourceResponse
    {
        return $resource
            ->setHeader('Content-Type', 'text/html; charset=utf-8')
            ->setHeader('X-Semitexa-Shell', 'leak')
            ->setHeader('Vary', 'X-Semitexa-Shell, Accept')
            ->setContent('<p>the page</p>');
    }
}
