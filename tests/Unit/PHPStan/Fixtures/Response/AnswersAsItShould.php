<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\Response;

use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\HttpResponse;

final class AnswersAsItShould implements TypedHandlerInterface
{
    public function handle(object $payload, ResourceResponse $resource): ResourceResponse
    {
        return $resource;
    }

    public function status(HttpResponse $response): int
    {
        return $response->getStatusCode();
    }
}
