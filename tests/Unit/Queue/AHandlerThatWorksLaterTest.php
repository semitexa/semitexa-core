<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Queue;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Http\Response\ResourceResponse;
use Semitexa\Core\Queue\HandlerExecution;
use Semitexa\Core\Queue\InProcessAsyncHandler;
use Semitexa\Core\Resource\JsonResourceResponse;

/**
 * tk-async-handler-beside-a-plain-resource-never-runs: the copy of an answer with no template could not be made, and
 * the log alone said so.
 */
final class AHandlerThatWorksLaterTest extends TestCase
{
    /** @param class-string<ResourceResponse> $resource */
    #[Test]
    #[DataProvider('answers')]
    public function it_gets_a_copy_of_what_was_built(string $resource, HandlerExecution $execution): void
    {
        $answer = new $resource();
        $answer->setContent('{"id":7}');
        $answer->setStatusCode(201);
        $handler = new class () {
            public ?ResourceResponse $got = null;

            public function handle(\stdClass $payload, ResourceResponse $resource): ResourceResponse
            {
                $this->got = $resource;

                return $resource->setContent('changed');
            }
        };

        self::assertTrue(InProcessAsyncHandler::schedule('Later', static fn (): object => $handler, new \stdClass(), $answer, '', $execution));

        self::assertInstanceOf($resource, $handler->got, 'outside a request it works at once');
        self::assertSame(201, $handler->got->getStatusCode());
        self::assertSame('{"id":7}', $answer->getContent(), 'and not on the answer itself');
    }

    /** @return iterable<string, array{class-string<ResourceResponse>, HandlerExecution}> */
    public static function answers(): iterable
    {
        foreach ([ResourceResponse::class, JsonResourceResponse::class] as $resource) {
            foreach ([HandlerExecution::Async, HandlerExecution::Queued] as $execution) {
                yield $resource . ', ' . $execution->value => [$resource, $execution];
            }
        }
    }
}
