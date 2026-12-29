<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\Response;

use Semitexa\Core\Contract\TypedHandlerInterface;
use Semitexa\Core\HttpResponse as Answer;

final class AnswersByItself implements TypedHandlerInterface
{
    public function handle(object $payload): ?Answer
    {
        return $payload instanceof \Countable ? Answer::json(['count' => \count($payload)]) : null;
    }

    public function empty(): Answer
    {
        return new Answer('', 204);
    }
}
