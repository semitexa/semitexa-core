<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Integration\Session;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Semitexa\Core\Redis\RedisConnectionPool;
use Semitexa\Core\Session\RedisSessionHandler;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Tests\Support\RequiresRedis;
use Swoole\Coroutine;

/**
 * RedisSessionHandler's two scripts on a real Redis: they let Session::save()
 * write an id only while it holds what was read
 * (tk-session-save-puts-back-what-it-read), and while it is still a session
 * (tk-session-inflight-request-rewrites-a-retired-session). And the marker a
 * sign-in leaves there, with the lifetime Redis gives it.
 */
final class RedisSessionHandlerWritesOnlyAHeldIdTest extends TestCase
{
    use RequiresRedis;

    private const PREFIX = 'semitexa_session:';
    private const MARKER = ['__retired__' => 1];

    /** @var list<string> */
    private array $ids = [];

    private ?Client $redis = null;

    protected function tearDown(): void
    {
        if ($this->redis !== null && $this->ids !== []) {
            $this->redis->del(array_map(static fn (string $id): string => self::PREFIX . $id, $this->ids));
        }
    }

    #[Test]
    public function a_held_id_is_written_with_its_lifetime(): void
    {
        $id = $this->id();
        $this->redis()->setex(self::PREFIX . $id, 50, '{"user_id":7,"__flash__":[]}');

        // verify:accept-test-change writeIfHeld() became replaceIfSame() (tk-session-save-puts-back-what-it-read), whose "written" is null; what Redis holds after it is still compared byte by byte
        $instead = $this->onHandler(static fn (RedisSessionHandler $h): ?array => $h->replaceIfSame($id, ['user_id' => 7, '__flash__' => []], ['user_id' => 7, 'cart' => 3, '__flash__' => []], 1800));

        self::assertNull($instead);
        self::assertSame('{"user_id":7,"cart":3,"__flash__":[]}', $this->redis()->get(self::PREFIX . $id));
        $ttl = $this->redis()->ttl(self::PREFIX . $id);
        self::assertGreaterThan(1700, $ttl);
        self::assertLessThanOrEqual(1800, $ttl);
    }

    #[Test]
    public function a_marked_id_is_left_as_it_is(): void
    {
        $id = $this->id();
        $this->onHandler(static fn (RedisSessionHandler $h) => $h->write($id, self::MARKER, 10));
        self::assertSame('{"__retired__":1}', $this->redis()->get(self::PREFIX . $id), 'what a sign-in leaves under the old id');

        // verify:accept-test-change writeIfHeld() became two calls (tk-session-save-puts-back-what-it-read): the write answers with the marker it found, and a new lifetime is refused as well
        [$instead, $prolonged] = $this->onHandler(static fn (RedisSessionHandler $h): array => [
            $h->replaceIfSame($id, ['user_id' => 7, '__flash__' => []], ['user_id' => 7, '__flash__' => []], 1800),
            $h->prolongIfHeld($id, 1800, self::MARKER),
        ]);

        self::assertSame(self::MARKER, $instead);
        self::assertFalse($prolonged);
        self::assertSame('{"__retired__":1}', $this->redis()->get(self::PREFIX . $id));
        $ttl = $this->redis()->ttl(self::PREFIX . $id);
        self::assertGreaterThan(0, $ttl, 'it still has an expiry (-1 is a key that never runs out)');
        self::assertLessThanOrEqual(10, $ttl, 'and it still runs out in its own time');
    }

    #[Test]
    public function an_id_redis_does_not_hold_is_not_created(): void
    {
        $id = $this->id();

        // verify:accept-test-change writeIfHeld() became two calls (tk-session-save-puts-back-what-it-read): [] is "not held", and the key is still looked for in Redis itself
        [$instead, $prolonged] = $this->onHandler(static fn (RedisSessionHandler $h): array => [
            $h->replaceIfSame($id, ['user_id' => 7, '__flash__' => []], ['user_id' => 7, '__flash__' => []], 1800),
            $h->prolongIfHeld($id, 1800, self::MARKER),
        ]);

        self::assertSame([], $instead);
        self::assertFalse($prolonged);
        self::assertSame(0, $this->redis()->exists(self::PREFIX . $id));
    }

    /** Another request's save landed since the read: it is answered with, and not written over. */
    #[Test]
    public function an_id_that_holds_something_else_is_left_as_it_is(): void
    {
        $id = $this->id();
        $this->redis()->setex(self::PREFIX . $id, 50, '{"user_id":7,"cart":1,"__flash__":[]}');

        $instead = $this->onHandler(static fn (RedisSessionHandler $h): ?array => $h->replaceIfSame($id, ['user_id' => 7, '__flash__' => []], ['user_id' => 7, 'theme' => 'dark', '__flash__' => []], 1800));

        self::assertSame(['user_id' => 7, 'cart' => 1, '__flash__' => []], $instead);
        self::assertSame('{"user_id":7,"cart":1,"__flash__":[]}', $this->redis()->get(self::PREFIX . $id));
        $ttl = $this->redis()->ttl(self::PREFIX . $id);
        self::assertGreaterThan(0, $ttl, 'it still runs out');
        self::assertLessThanOrEqual(50, $ttl, 'and was given no new lifetime');
    }

    /** An object a handler put into the session is stored as `{}` and read as [], which is written `[]`. */
    #[Test]
    public function an_empty_object_in_the_session_does_not_read_as_a_change(): void
    {
        $id = $this->id();
        $this->redis()->setex(self::PREFIX . $id, 50, '{"filters":{},"user_id":7,"__flash__":[]}');

        $instead = $this->onHandler(static fn (RedisSessionHandler $h): ?array => $h->replaceIfSame($id, $h->read($id), ['filters' => [], 'user_id' => 8, '__flash__' => []], 1800));

        self::assertNull($instead);
        self::assertSame('{"filters":[],"user_id":8,"__flash__":[]}', $this->redis()->get(self::PREFIX . $id));
    }

    #[Test]
    public function a_new_lifetime_leaves_what_redis_holds(): void
    {
        $id = $this->id();
        $this->redis()->setex(self::PREFIX . $id, 50, '{"filters":{},"user_id":7,"__flash__":[]}');

        self::assertTrue($this->onHandler(static fn (RedisSessionHandler $h): bool => $h->prolongIfHeld($id, 1800, self::MARKER)));
        self::assertSame('{"filters":{},"user_id":7,"__flash__":[]}', $this->redis()->get(self::PREFIX . $id));
        self::assertGreaterThan(1700, $this->redis()->ttl(self::PREFIX . $id));

        // SESSION_LIFETIME=0 is a session that never runs out, as write() stores it.
        self::assertTrue($this->onHandler(static fn (RedisSessionHandler $h): bool => $h->prolongIfHeld($id, 0, self::MARKER)));
        self::assertSame(-1, $this->redis()->ttl(self::PREFIX . $id));
        self::assertNull($this->onHandler(static fn (RedisSessionHandler $h): ?array => $h->replaceIfSame($id, $h->read($id), ['user_id' => 7, '__flash__' => []], 0)));
        self::assertSame(-1, $this->redis()->ttl(self::PREFIX . $id));
    }

    /** The whole of it, through Session: a request in flight across a sign-out. */
    #[Test]
    public function a_request_in_flight_across_a_sign_out_does_not_bring_the_session_back(): void
    {
        $id = $this->id();
        $this->redis()->setex(self::PREFIX . $id, 600, '{"user_id":7,"__flash__":[]}');

        $guestId = $this->onHandler(function (RedisSessionHandler $h) use ($id): string {
            $poll = Session::open($id, $h, 'semitexa_session');
            $out = Session::open($id, $h, 'semitexa_session');
            $out->clear();
            $out->regenerate();
            $out->save();
            $this->ids[] = $out->getSessionIdForCookie();

            self::assertSame(7, $poll->get('user_id'));
            $poll->save();
            self::assertTrue($poll->isOnRetiredId());
            self::assertNull(Session::open($id, $h, 'semitexa_session')->get('user_id'));

            return $out->getSessionIdForCookie();
        });

        self::assertSame('{"__retired__":1}', $this->redis()->get(self::PREFIX . $id));
        $ttl = $this->redis()->ttl(self::PREFIX . $id);
        self::assertGreaterThan(0, $ttl);
        self::assertLessThanOrEqual(Session::RETIRED_ID_GRACE_SECONDS, $ttl);
        $guest = $this->redis()->get(self::PREFIX . $guestId);
        self::assertIsString($guest);
        self::assertStringContainsString('"__flash__":[]', $guest, 'the guest session the sign-out left');
        self::assertStringNotContainsString('user_id', $guest);
    }

    /**
     * @template T
     * @param \Closure(RedisSessionHandler): T $work
     * @return T
     */
    private function onHandler(\Closure $work): mixed
    {
        $config = self::redisConfig(self::reachableRedisHost());
        $results = [];
        $failure = null;
        Coroutine\run(static function () use ($config, $work, &$results, &$failure): void {
            try {
                $results[] = $work(new RedisSessionHandler(new RedisConnectionPool(1, $config)));
            } catch (\Throwable $e) {
                $failure = $e;
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
        self::assertCount(1, $results, 'the work ran');

        return $results[0];
    }

    private function id(): string
    {
        return $this->ids[] = Session::generateId();
    }

    private function redis(): Client
    {
        return $this->redis ??= new Client(self::redisConfig(self::reachableRedisHost()) + ['read_write_timeout' => 5]);
    }
}
