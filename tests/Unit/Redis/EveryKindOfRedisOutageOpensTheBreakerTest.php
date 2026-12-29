<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Redis;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\ClientInterface;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\TimeoutException;
use Semitexa\Core\Redis\RedisCircuitBreaker;
use Semitexa\Core\Redis\RedisConnectionPool;
use Semitexa\Core\Redis\RedisUnavailableException;

/**
 * tk-predis-3-security-advisories: Predis 3 reports an unreachable Redis with
 * classes Predis 2 did not have. A refused connect, a failed DNS lookup and a
 * connect timeout are a StreamInitException; a read that timed out is a
 * TimeoutException. Neither is a ConnectionException, which is all the breaker
 * and the pool caught: on Predis 3 an outage would never have opened the
 * breaker, and every request would have paid the full connect timeout again.
 *
 * The failures here are Predis's own, from real sockets: a double would throw
 * whatever the test told it to and prove nothing about the library.
 */
final class EveryKindOfRedisOutageOpensTheBreakerTest extends TestCase
{
    /** @var resource|null a listening socket nobody accepts on: it connects, and never answers */
    private $silentServer = null;

    protected function tearDown(): void
    {
        if (is_resource($this->silentServer)) {
            fclose($this->silentServer);
        }
        $this->silentServer = null;
    }

    #[Test]
    public function a_refused_connect_opens_the_breaker_on_its_second_failure(): void
    {
        $breaker = self::breaker();
        $attempts = 0;
        $call = function () use (&$attempts): mixed {
            $attempts++;

            return $this->refusedClient()->get('k');
        };

        self::assertInstanceOf(StreamInitException::class, $this->failureOf($breaker, $call));
        self::assertFalse($breaker->isOpen(), 'one failure is not an outage');
        self::assertInstanceOf(StreamInitException::class, $this->failureOf($breaker, $call));
        self::assertTrue($breaker->isOpen());

        $refused = $this->failureOf($breaker, $call);
        self::assertInstanceOf(RedisUnavailableException::class, $refused);
        self::assertInstanceOf(StreamInitException::class, $refused->getPrevious());
        self::assertSame(2, $attempts, 'the third call failed fast, without a connect');
    }

    #[Test]
    public function a_read_that_times_out_opens_the_breaker_on_its_second_failure(): void
    {
        $breaker = self::breaker();
        $call = fn (): mixed => $this->silentClient()->get('k');

        self::assertInstanceOf(TimeoutException::class, $this->failureOf($breaker, $call));
        self::assertInstanceOf(TimeoutException::class, $this->failureOf($breaker, $call));
        self::assertTrue($breaker->isOpen());

        $refused = $this->failureOf($breaker, $call);
        self::assertInstanceOf(RedisUnavailableException::class, $refused);
        self::assertInstanceOf(TimeoutException::class, $refused->getPrevious());
    }

    #[Test]
    public function a_client_whose_read_timed_out_is_left_disconnected(): void
    {
        $client = $this->silentClient();
        try {
            $client->get('k');
            self::fail('expected a timeout');
        } catch (TimeoutException) {
            // The pool relies on this: a timed-out client holds no reply that a
            // later command could read as its own.
            self::assertFalse($client->getConnection()->isConnected());
        }
    }

    #[Test]
    public function a_read_safe_to_repeat_is_retried_once_on_a_refused_connect_and_then_opens_the_breaker(): void
    {
        $made = 0;
        $pool = new RedisConnectionPool(1, [], self::breaker(), function () use (&$made): ClientInterface {
            $made++;

            return $this->refusedClient();
        });

        try {
            $pool->withIdempotentRead(static fn (ClientInterface $redis): mixed => $redis->get('semitexa_session:abc'));
            self::fail('expected the read to fail');
        } catch (StreamInitException) {
            self::assertSame(2, $made, 'the read was tried again on a fresh client');
            self::assertTrue($pool->isCircuitOpen(), 'the retry that failed too is the second failure');
        }

        $this->expectException(RedisUnavailableException::class);
        $pool->withConnection(static fn (ClientInterface $redis): mixed => $redis->get('k'));
    }

    /**
     * On a clock that stands still: what is asked here is which failures open it, not for how long. On the real one the
     * first line it logs in a bare process builds the container, and with other suites running that took longer than the
     * two seconds it stays open for (tk-core-breaker-test-races-the-container).
     */
    private static function breaker(): RedisCircuitBreaker
    {
        return new RedisCircuitBreaker(clock: static fn (): float => 100.0);
    }

    /** @param \Closure(): mixed $call */
    private function failureOf(RedisCircuitBreaker $breaker, \Closure $call): \Throwable
    {
        try {
            $breaker->call($call);
        } catch (\Throwable $e) {
            return $e;
        }

        self::fail('expected the call to fail');
    }

    private function refusedClient(): Client
    {
        // Port 1 on loopback: nothing listens there, the connect is refused at once.
        return new Client(['scheme' => 'tcp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 0.5]);
    }

    private function silentClient(): Client
    {
        if ($this->silentServer === null) {
            $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
            self::assertIsResource($server, "could not listen on loopback: {$errstr}");
            $this->silentServer = $server;
        }
        $name = (string) stream_socket_get_name($this->silentServer, false);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);

        return new Client([
            'scheme' => 'tcp',
            'host' => '127.0.0.1',
            'port' => $port,
            'timeout' => 0.5,
            'read_write_timeout' => 0.2,
        ]);
    }
}
