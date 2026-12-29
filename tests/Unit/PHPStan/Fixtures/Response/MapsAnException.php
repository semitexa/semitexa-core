<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\Response;

use Semitexa\Core\Contract\ExceptionResponseMapperInterface;
use Semitexa\Core\Discovery\ResolvedRouteMetadata;
use Semitexa\Core\HttpResponse;
use Semitexa\Core\Request;

final class MapsAnException implements ExceptionResponseMapperInterface
{
    public function map(\Throwable $e, Request $request, ResolvedRouteMetadata $metadata): HttpResponse
    {
        return HttpResponse::text($e->getMessage(), 500);
    }
}
