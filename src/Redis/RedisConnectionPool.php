<?php

declare(strict_types=1);

namespace Semitexa\Core\Redis;

use Predis\Client;
use Predis\ClientInterface;
use Predis\Connection\ConnectionException;
use Predis\Connection\Resource\Exception\StreamInitException;
use Predis\Response\ServerException;
use Predis\TimeoutException;
use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * Coroutine-safe Redis connection pool backed by Swoole\Coroutine\Channel.
 *
 * Each Predis Client in the pool owns an exclusive TCP connection.
 * Coroutines borrow a client via get(), use it for one or more commands,
 * then return it via put(). This prevents protocol interleaving.
 *
 * In non-Swoole environments (CLI, tests), falls back to a single shared client.
 */
final class RedisConnectionPool
{
    private ?\Swoole\Coroutine\Channel $pool = null;
    private ?ClientInterface $cliFallback = null;

    private string $scheme;
    private string $host;
    private int $port;
    private string $password;
    private int $size;
    private RedisCircuitBreaker $circuit;

    /** @var \WeakMap<ClientInterface, float> when each client last went back into the pool */
    private \WeakMap $returnedAt;

    /**
     * Clients alive beyond the pool's size: made by a borrow that timed out,
     * retired when a return finds the pool full. At most $size, so a stalled
     * Redis under a thousand concurrent requests gets $size more connections,
     * not a thousand (pool 2 + 50 borrowers held 3 s opened 50 before).
     * Per worker, like the pool; no yield between its check and its change.
     */
    private int $extra = 0;

    private bool $warnedExhausted = false;

    /**
     * A client idle at least this long is PINGed before use. After a Redis
     * restart every pooled socket is dead, and the first command on each would
     * fail — while the breaker is open nothing uses them, so by the time Redis
     * is back they have all been idle longer than this.
     */
    private const IDLE_PING_AFTER_SECONDS = 1.0;

    /**
     * All bounded so a slow/broken Redis or a momentarily-exhausted pool can never
     * suspend a Swoole coroutine forever — an indefinite blocking read or an
     * unbounded channel pop is what triggers the "all coroutines asleep - deadlock"
     * worker crash behind held-open SSE feeds.
     */
    private const CONNECT_TIMEOUT_SECONDS = 3.0;
    private const READ_WRITE_TIMEOUT_SECONDS = 5.0;
    private const BORROW_TIMEOUT_SECONDS = 2.0;
    private const RETURN_TIMEOUT_SECONDS = 0.05;

    /**
     * @param int $size Number of connections in the pool
     * @param array{scheme?:string, host?:string, port?:int, password?:string} $config Redis connection params
     * @param (\Closure(): ClientInterface)|null $clientFactory builds the pool's clients instead of
     *                                                          Predis; injectable for tests
     */
    public function __construct(
        int $size,
        array $config,
        ?RedisCircuitBreaker $circuit = null,
        private readonly ?\Closure $clientFactory = null,
    ) {
        $this->circuit = $circuit ?? new RedisCircuitBreaker();
        $this->returnedAt = new \WeakMap();
        if ($size < 1) {
            throw new \InvalidArgumentException('Redis pool size must be at least 1');
        }

        $this->size = $size;
        $this->scheme = $config['scheme'] ?? 'tcp';
        $this->host = $config['host'] ?? '127.0.0.1';
        $this->port = $config['port'] ?? 6379;
        $this->password = $config['password'] ?? '';
    }

    /**
     * Initialize the pool. Must be called inside a Swoole worker (after fork).
     * Safe to call multiple times (idempotent).
     */
    public function boot(): void
    {
        if ($this->pool !== null) {
            return;
        }

        if (\Swoole\Coroutine::getCid() < 0) {
            return;
        }

        $pool = new \Swoole\Coroutine\Channel($this->size);

        for ($i = 0; $i < $this->size; $i++) {
            $pool->push($this->createClient());
        }

        $this->pool = $pool;
    }

    /**
     * Borrow a Redis client from the pool.
     * Blocks the coroutine until a connection is available.
     */
    public function get(): ClientInterface
    {
        if ($this->pool === null && \Swoole\Coroutine::getCid() >= 0) {
            $this->boot();
        }

        if ($this->pooled()) {
            // Bounded borrow: an unbounded pop() on a momentarily-exhausted pool
            // (e.g. every connection held by a stalled read) suspends this
            // coroutine with no producer to wake it — a worker-killing deadlock.
            // On timeout, hand out a fresh (over-cap) client so the caller can
            // proceed, at most $size of them; put() retires one when the pool
            // is already full. Past that bound the borrow fails like an outage.
            \assert($this->pool !== null);
            $client = $this->pool->pop(self::BORROW_TIMEOUT_SECONDS);
            if ($client instanceof ClientInterface) {
                return $client;
            }
            if ($this->extra >= $this->size) {
                if (!$this->warnedExhausted) {
                    $this->warnedExhausted = true;
                    StaticLoggerBridge::warning('redis', 'Redis pool exhausted; refusing borrows until a client comes back.', [
                        'size' => $this->size,
                        'extra' => $this->extra,
                    ]);
                }

                throw RedisUnavailableException::poolExhausted($this->size, $this->extra, self::BORROW_TIMEOUT_SECONDS);
            }
            $this->extra++;

            return $this->createClient();
        }

        // CLI fallback: single shared client. Also outside a coroutine once the
        // pool exists: its channel cannot be used there (Swoole ends the process
        // with "API must be called in the coroutine", no exception to catch).
        return $this->cliFallback ??= $this->createClient();
    }

    /**
     * Return a Redis client to the pool after use.
     */
    public function put(ClientInterface $client): void
    {
        $this->returnedAt[$client] = microtime(true);
        if ($this->pooled()) {
            // Non-blocking return: if the pool is already full (an over-cap client
            // created by a timed-out get()), drop this one instead of blocking on
            // a full channel — a blocking push would be the same deadlock, inverted.
            $this->pushOrRetire($client);
            return;
        }

        // CLI: nothing to return
    }

    /**
     * Execute a callback with a borrowed connection, auto-returning on completion.
     *
     * @template T
     * @param callable(ClientInterface): T $callback
     * @return T
     */
    public function withConnection(callable $callback): mixed
    {
        // While Redis is unreachable every call fails fast instead of paying a
        // connect (or DNS) timeout, so an outage costs callers nothing extra.
        // The callback runs exactly once: replaying it after a lost response
        // could apply a non-idempotent command (INCR, RPUSH) twice.
        return $this->circuit->call(fn (): mixed => $this->runWithConnection($callback));
    }

    /**
     * withConnection() for a read that is safe to run twice (a GET): a
     * connection-level failure is answered by one retry on fresh clients, so
     * one dead socket does not cost the caller its answer (a session read that
     * failed served the request a guest session). Each attempt goes through
     * the breaker, so a retry that fails too is the second failure, and the
     * breaker opens. Reads only: a write cut off mid-reply may have been
     * applied, and running it again would apply it twice.
     *
     * @template T
     * @param callable(ClientInterface): T $read
     * @return T
     */
    public function withIdempotentRead(callable $read): mixed
    {
        try {
            return $this->withConnection($read);
        } catch (ConnectionException | TimeoutException | StreamInitException $e) {
            if (RedisCircuitBreaker::cancelledByDrain($e)) {
                throw $e;
            }
            // After a restart every idle client is dead, not just the one that failed.
            $this->discardIdleClients();

            return $this->withConnection($read);
        }
    }

    /**
     * A borrowed client, checked with a PING when it sat in the pool long
     * enough for its socket to have died (a Redis restart, a proxy closing
     * idle connections). A dead one is replaced, together with every other
     * idle client — after a restart they are all dead — by a fresh client.
     * PING is safe to repeat; the caller's commands are never replayed.
     */
    private function usableClient(): ClientInterface
    {
        $client = $this->get();
        $idleSince = $this->returnedAt[$client] ?? null;
        if ($idleSince === null
            || !$client->getConnection()->isConnected()
            || microtime(true) - $idleSince < self::IDLE_PING_AFTER_SECONDS
        ) {
            return $client;
        }

        try {
            $client->ping();

            return $client;
        } catch (ConnectionException | TimeoutException | StreamInitException) {
            try {
                $client->disconnect();
            } catch (\Throwable) {
                // A dead socket cannot be closed cleanly; it is dropped either way.
            }
            $this->discardIdleClients();

            return $this->createClient();
        } catch (ServerException $e) {
            // Redis answered with an error (-LOADING, say): the reply was read
            // whole and the socket is in step. Back into the pool, or a pooled
            // client is lost until the worker restarts.
            $this->put($client);

            throw $e;
        } catch (\Throwable $e) {
            // Anything else leaves the client mid-reply: above all a coroutine
            // cancelled while it waited for the PONG (Coroutine::cancel(...,
            // true) throws CanceledException right there; an SSE stream whose
            // browser left is cancelled so). The client still says it is
            // connected, and the next command on it fails with "Error while
            // reading line from the server" (measured: Swoole 6.2, Predis 2.4).
            // Put back, that error landed on another request's session read,
            // opened the breaker for seconds, and served guest sessions that
            // then failed CSRF. Reported 2026-11-16.
            $this->replace($client);

            throw $e;
        }
    }

    /** Disconnect every idle pooled client and put fresh (unconnected) ones in their place. */
    private function discardIdleClients(): void
    {
        if (!$this->pooled()) {
            $this->cliFallback = null;

            return;
        }
        \assert($this->pool !== null);
        $idleCount = $this->pool->length();
        for ($i = is_int($idleCount) ? $idleCount : 0; $i > 0; $i--) {
            $idle = $this->pool->pop(self::RETURN_TIMEOUT_SECONDS);
            if (!$idle instanceof ClientInterface) {
                break;
            }
            try {
                $idle->disconnect();
            } catch (\Throwable) {
                // A dead socket cannot be closed cleanly; it is dropped either way.
            }
            if (!$this->pool->push($this->createClient(), self::RETURN_TIMEOUT_SECONDS)) {
                break;
            }
        }
    }

    public function isCircuitOpen(): bool
    {
        return $this->circuit->isOpen();
    }

    /**
     * @template T
     * @param callable(ClientInterface): T $callback
     * @return T
     */
    private function runWithConnection(callable $callback): mixed
    {
        $client = $this->usableClient();
        try {
            return $callback($client);
        } catch (\Throwable $e) {
            // On error the connection may be broken or out of step: never back.
            $this->replace($client);
            throw $e;
        } finally {
            // Only return if no exception (exception path creates a new one above)
            if (!isset($e)) {
                $this->put($client);
            }
        }
    }

    /**
     * Close a client that may hold a reply nobody read, and put a fresh one in
     * its place: a client goes back into the pool only when its last reply was
     * read whole.
     */
    private function replace(ClientInterface $client): void
    {
        try {
            $client->disconnect();
        } catch (\Throwable) {
            // A broken client may not close cleanly; it is dropped either way.
        }

        if (!$this->pooled()) {
            $this->cliFallback = null;

            return;
        }

        try {
            // Bounded, like put(): when the client was an over-cap extra the
            // channel is already full, and an unbounded push would suspend this
            // coroutine forever. Drop the replacement instead.
            $this->pushOrRetire($this->createClient());
        } catch (\Throwable) {
            // Pool might be closed or replacement creation failed; ignore
        }
    }

    /**
     * Whether the channel pool serves this call: it exists and the caller runs
     * in a coroutine. A worker that booted the pool in a coroutine can still
     * call outside one (a CLI step after Coroutine\run, a test after a
     * coroutine test); there the shared CLI client serves instead.
     */
    private function pooled(): bool
    {
        return $this->pool !== null && \Swoole\Coroutine::getCid() >= 0;
    }

    public function getSize(): int
    {
        return $this->size;
    }

    /**
     * Back into the pool within RETURN_TIMEOUT_SECONDS, or retired: a full pool
     * means this client is one over the cap. A cancel inside that wait
     * (Coroutine::cancel(..., true) throws CanceledException there) leaves it over
     * the cap all the same, so it is retired before the cancel goes on: thrown
     * past retire(), the client stayed open and the pool counted it for good, one
     * step nearer to "exhausted" (tk-cancel-during-full-pool-put-leaks-an-extra).
     */
    private function pushOrRetire(ClientInterface $client): void
    {
        \assert($this->pool !== null);
        try {
            $pushed = $this->pool->push($client, self::RETURN_TIMEOUT_SECONDS);
        } catch (\Throwable $cutOff) {
            $this->retire($client);
            throw $cutOff;
        }
        if (!$pushed) {
            $this->retire($client);
        }
    }

    /** A client the full pool has no room for: one fewer alive beyond the size. */
    private function retire(ClientInterface $client): void
    {
        if ($this->extra > 0 && --$this->extra === 0) {
            $this->warnedExhausted = false;
        }
        try {
            $client->disconnect();
        } catch (\Throwable) {
            // Ignore — the client is being discarded anyway.
        }
    }

    private function createClient(): ClientInterface
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)();
        }
        $params = [
            'scheme' => $this->scheme,
            'host'   => $this->host,
            'port'   => $this->port,
            // Bounded connect + read/write timeouts: an indefinite blocking read
            // (Redis slow/restarted, half-open socket) is the classic Swoole
            // worker deadlock. On timeout Predis throws → withConnection() discards
            // the connection and creates a fresh one, so the pool self-heals.
            'timeout'            => self::CONNECT_TIMEOUT_SECONDS,
            'read_write_timeout' => self::READ_WRITE_TIMEOUT_SECONDS,
        ];

        if ($this->password !== '') {
            $params['password'] = $this->password;
        }

        // Predis's own factory skips AUTH for the password "0" (empty("0")).
        return new Client($params, ['connections' => new RedisConnectionFactory()]);
    }
}
