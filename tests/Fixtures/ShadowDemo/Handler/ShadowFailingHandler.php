<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Fixtures\ShadowDemo\Handler;

use Semitexa\Core\Attribute\AsPayloadHandler;
use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Tests\Fixtures\ShadowDemo\Payload\ShadowFailingPayload;

#[AsPayloadHandler(payload: ShadowFailingPayload::class, resource: ResourceResponse::class)]
final class ShadowFailingHandler implements TypedHandlerInterface
{
    public function handle(ShadowFailingPayload $payload, ResourceResponse $resource): ResourceResponse
    {
        throw new \RuntimeException('Semitexa internals at /var/www/html/src/Secret.php');
    }
}
