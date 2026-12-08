<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Redis;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Redis\RedisConnectionPool;
use Swoole\Coroutine;

/**
 * A pool booted inside a coroutine was used outside one later in the same
 * process: get() popped its channel there, and Swoole ended the process with
 * "API must be called in the coroutine", no exception to catch. The combined
 * test run (core+ssr+locale+os+testing+src/modules) died that way with exit
 * 255 and no message, in an os test whose ORM write published an SSE
 * invalidation through the pool a coroutine test had booted
 * (tk-combined-suites-die-exit-255).
 */
final class PoolOutsideACoroutineUsesTheCliClientTest extends TestCase
{
    /** Separate: before the fix this test ends the PHP process, not fails it. */
    #[Test]
    #[RunInSeparateProcess]
    public function a_pool_booted_in_a_coroutine_serves_a_later_non_coroutine_call_from_the_cli_client(): void
    {
        $pool = new RedisConnectionPool(2, ['host' => '127.0.0.1', 'port' => 6379]);
        $pooled = null;
        Coroutine\run(function () use ($pool, &$pooled): void {
            $pooled = $pool->get();
            $pool->put($pooled);
        });
        self::assertNotNull((new \ReflectionProperty(RedisConnectionPool::class, 'pool'))->getValue($pool), 'the coroutine booted the channel pool');

        $first = $pool->get();
        $pool->put($first);
        $second = $pool->get();

        self::assertSame($first, $second, 'outside a coroutine the one shared CLI client serves');
        self::assertNotSame($pooled, $first, 'not a client from the channel');
    }
}
