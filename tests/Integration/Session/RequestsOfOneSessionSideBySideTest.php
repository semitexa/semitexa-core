<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Integration\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Csrf\CsrfToken;
use Semitexa\Core\Redis\RedisConnectionPool;
use Semitexa\Core\Session\RedisSessionHandler;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;
use Semitexa\Core\Session\SwooleSessionTableHolder;
use Semitexa\Core\Session\SwooleTableSessionHandler;
use Semitexa\Core\Tests\Support\RequiresRedis;
use Swoole\Atomic;
use Swoole\Coroutine;
use Swoole\Table;

/**
 * Two requests of one browser on one session, each opened before the other
 * saved (tk-session-save-puts-back-what-it-read). save() wrote the whole
 * session the request had read, so the one that ended last put it back: a
 * message the other had left ("Saved.") and a value it had set were gone.
 *
 * Every case on every store a session can live in: the Swoole table, Redis,
 * and a handler that only reads and writes.
 */
#[RequiresPhpExtension('swoole')]
final class RequestsOfOneSessionSideBySideTest extends TestCase
{
    use RequiresRedis;

    private const LIFETIME = 1800;

    /** @var list<string> */
    private array $ids = [];

    /** @return iterable<string, array{string}> */
    public static function stores(): iterable
    {
        yield 'the Swoole table' => ['table'];
        yield 'Redis' => ['redis'];
        yield 'a handler that only reads and writes' => ['plain'];
    }

    /** The case the Apart Space project met: a page's request in flight while a form is saved. */
    #[Test]
    #[DataProvider('stores')]
    public function a_request_that_changed_nothing_leaves_what_another_stored_meanwhile(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['user_id' => 7, '__flash__' => []]);

            $page = $this->open($id, $handler);
            $form = $this->open($id, $handler);
            $form->set('cart', ['a']);
            $form->flash('notice', 'Saved');
            $form->save();
            self::assertSame(7, $page->get('user_id'));
            self::assertNull($page->get('cart'), 'a request sees the session as it was when it opened it');
            $page->save();

            self::assertFalse($page->isOnRetiredId());
            self::assertSame(['user_id' => 7, 'cart' => ['a'], '__flash__' => ['notice' => 'Saved']], $handler->read($id));
        });
    }

    #[Test]
    #[DataProvider('stores')]
    public function changes_of_different_keys_are_all_kept(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['user_id' => 7, 'draft' => 'x', 'cart' => 1, '__flash__' => []]);

            $one = $this->open($id, $handler);
            $two = $this->open($id, $handler);
            $three = $this->open($id, $handler);
            $one->set('theme', 'dark');
            $one->remove('draft');
            $two->set('cart', 2);
            $two->flash('notice', 'Saved');
            $three->flash('hint', 'Look');
            $three->save();
            $two->save();
            $one->save();

            // Compared by key: which of the two new messages stands first says who saved first, no more.
            $stored = $handler->read($id);
            self::assertSame(['hint' => 'Look', 'notice' => 'Saved'], $stored['__flash__'] ?? null);
            unset($stored['__flash__']);
            self::assertSame(['user_id' => 7, 'cart' => 2, 'theme' => 'dark'], $stored);
        });
    }

    #[Test]
    #[DataProvider('stores')]
    public function of_two_changes_of_one_key_the_later_save_has_the_word(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['cart' => ['a'], 'seen' => 1, '__flash__' => []]);

            $slow = $this->open($id, $handler);
            $quick = $this->open($id, $handler);
            $slow->set('cart', ['a', 'b']);
            // Set to the value it had: this request's word on the key all the same.
            $slow->set('seen', 1);
            $quick->set('cart', ['a', 'c']);
            $quick->set('seen', 2);
            $quick->save();
            $slow->save();

            self::assertSame(['cart' => ['a', 'b'], 'seen' => 1, '__flash__' => []], $handler->read($id));
        });
    }

    /** Neither a removed key nor a cleared session comes back with a request that had read it. */
    #[Test]
    #[DataProvider('stores')]
    public function what_another_request_took_away_does_not_come_back(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['user_id' => 7, 'draft' => 'x', '__flash__' => ['notice' => 'Saved']]);

            $slow = $this->open($id, $handler);
            $slower = $this->open($id, $handler);
            $quick = $this->open($id, $handler);
            $quick->remove('draft');
            $quick->save();
            $slow->set('theme', 'dark');
            $slow->save();
            self::assertSame(['user_id' => 7, '__flash__' => ['notice' => 'Saved'], 'theme' => 'dark'], $this->byKey($handler->read($id), ['user_id', '__flash__', 'theme']));

            $clears = $this->open($id, $handler);
            $clears->clear();
            $clears->set('fresh', true);
            $clears->save();
            $slower->set('cart', 1);
            $slower->save();
            self::assertSame(['fresh' => true, 'cart' => 1, '__flash__' => []], $this->byKey($handler->read($id), ['fresh', 'cart', '__flash__']));
        });
    }

    /** A message went with the first request that ended after it, shown or not. */
    #[Test]
    #[DataProvider('stores')]
    public function a_message_waits_for_the_request_that_reads_it_and_is_gone_after(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['user_id' => 7, '__flash__' => []]);

            $form = $this->open($id, $handler);
            $form->flash('notice', 'Saved');
            self::assertNull($form->getFlash('notice'), 'it is for a later request');
            $form->save();

            $poll = $this->open($id, $handler);
            $poll->set('seen', true);
            $poll->save();

            $page = $this->open($id, $handler);
            self::assertSame('Saved', $page->getFlash('notice'));
            self::assertSame('none', $page->getFlash('notice', 'none'), 'once');
            $page->save();

            self::assertSame('none', $this->open($id, $handler)->getFlash('notice', 'none'));
            self::assertSame(['user_id' => 7, 'seen' => true, '__flash__' => []], $this->byKey($handler->read($id), ['user_id', 'seen', '__flash__']));
        });
    }

    /** The page that shows "Saved" ends after the next form left "Deleted": that one is shown by the page after it. */
    #[Test]
    #[DataProvider('stores')]
    public function a_message_left_while_another_was_read_is_still_to_come(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['__flash__' => ['notice' => 'Saved']]);

            $page = $this->open($id, $handler);
            self::assertSame('Saved', $page->getFlash('notice'));
            $form = $this->open($id, $handler);
            $form->flash('notice', 'Deleted');
            $form->save();
            $page->save();

            self::assertSame('Deleted', $this->open($id, $handler)->getFlash('notice'));
        });
    }

    /**
     * A sign-in moves the session to a new id. What another request stored
     * under the old one since the sign-in began goes along, and the old one
     * opens nothing.
     */
    #[Test]
    #[DataProvider('stores')]
    public function a_new_id_takes_along_what_another_request_stored_meanwhile(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['__csrf__' => ['value' => 'known before the sign-in'], '__flash__' => []]);

            $signIn = $this->open($id, $handler);
            $guest = $this->open($id, $handler);
            $signIn->regenerate();
            $signIn->set('user_id', 7);
            $guest->set('cart', ['a']);
            $guest->save();
            $signIn->save();

            self::assertFalse($signIn->isOnRetiredId());
            $new = $this->ids[] = $signIn->getSessionIdForCookie();
            self::assertNotSame($id, $new);
            $token = $signIn->getPayload(CsrfToken::class)->getValue();
            self::assertNotSame('known before the sign-in', $token);
            self::assertSame(
                ['__csrf__' => ['value' => $token], 'user_id' => 7, 'cart' => ['a'], '__flash__' => []],
                $this->byKey($handler->read($new), ['__csrf__', 'user_id', 'cart', '__flash__']),
            );
            self::assertSame(Session::RETIRED_MARKER, $handler->read($id));
        });
    }

    /** What a request has saved is no change of its any more: a second save() does not put it over what came after. */
    #[Test]
    #[DataProvider('stores')]
    public function a_second_save_starts_from_the_first(string $store): void
    {
        $this->on($store, function (SessionHandlerInterface $handler): void {
            $id = $this->held($handler, ['step' => 1, '__flash__' => []]);

            $long = $this->open($id, $handler);
            $long->set('step', 2);
            $long->flash('notice', 'Halfway');
            $long->save();
            $other = $this->open($id, $handler);
            self::assertSame('Halfway', $other->getFlash('notice'));
            $other->set('step', 3);
            $other->save();
            $long->set('done', true);
            $long->save();
            self::assertSame([2, true], [$long->get('step'), $long->get('done')], 'it goes on with what it saw and did itself');

            self::assertSame(['step' => 3, 'done' => true, '__flash__' => []], $this->byKey($handler->read($id), ['step', 'done', '__flash__']));
        });
    }

    /**
     * Several requests on one session, again and again, each changing a key
     * of its own. Every one finds at each opening what it stored last: a save
     * written over by another would show as an older number.
     */
    #[Test]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function requests_in_several_processes_lose_no_change_of_each_other(): void
    {
        $table = $this->table();
        $handler = new SwooleTableSessionHandler($table, SwooleSessionTableHolder::createLocks());
        $id = $this->held($handler, ['user_id' => 7, '__flash__' => []]);
        $rounds = 3000;
        $lost = new Atomic(0);
        $ready = new Atomic(0);
        $children = [];
        foreach (['b', 'c', 'd'] as $key) {
            $pid = pcntl_fork();
            if ($pid < 0) {
                self::fail('fork failed');
            }
            if ($pid === 0) {
                // Killed, not exited: this is a copy of the test runner, and
                // it must not finish the run a second time.
                try {
                    $lost->add($this->countLostChanges($handler, $id, $key, $rounds, $ready));
                } catch (\Throwable) {
                    $lost->add(1_000_000);
                } finally {
                    posix_kill(posix_getpid(), SIGKILL);
                }
            }
            $children[] = $pid;
        }

        $lostHere = $this->countLostChanges($handler, $id, 'a', $rounds, $ready);
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        self::assertSame(4, $ready->get(), 'all four ran');
        self::assertSame([0, 0], [$lostHere, $lost->get()], 'a million is a process that did not run beside the others');
        self::assertSame(
            ['user_id' => 7, 'a' => $rounds, 'b' => $rounds, 'c' => $rounds, 'd' => $rounds, '__flash__' => []],
            $this->byKey($handler->read($id), ['user_id', 'a', 'b', 'c', 'd', '__flash__']),
        );
    }

    /** The same on Redis, where every call to it lets the other requests of the worker run. */
    #[Test]
    public function requests_in_several_coroutines_lose_no_change_of_each_other(): void
    {
        $config = self::redisConfig(self::reachableRedisHost());
        $rounds = 100;
        $lost = [];
        $stored = [];
        $failure = null;
        Coroutine\run(function () use ($config, $rounds, &$lost, &$stored, &$failure): void {
            try {
                $handler = new RedisSessionHandler(new RedisConnectionPool(4, $config));
                $id = $this->held($handler, ['user_id' => 7, '__flash__' => []]);
                $waits = new Coroutine\WaitGroup();
                foreach (['a', 'b', 'c', 'd'] as $key) {
                    $waits->add();
                    Coroutine::create(function () use ($handler, $id, $key, $rounds, $waits, &$lost, &$failure): void {
                        try {
                            $lost[$key] = $this->countLostChanges($handler, $id, $key, $rounds);
                        } catch (\Throwable $e) {
                            $failure = $e;
                        } finally {
                            $waits->done();
                        }
                    });
                }
                $waits->wait();
                $stored = $handler->read($id);
                $this->forget($handler);
            } catch (\Throwable $e) {
                $failure = $e;
            }
        });
        if ($failure !== null) {
            throw $failure;
        }

        ksort($lost);
        self::assertSame(['a' => 0, 'b' => 0, 'c' => 0, 'd' => 0], $lost);
        self::assertSame(
            ['user_id' => 7, 'a' => $rounds, 'b' => $rounds, 'c' => $rounds, 'd' => $rounds, '__flash__' => []],
            $this->byKey($stored, ['user_id', 'a', 'b', 'c', 'd', '__flash__']),
        );
    }

    /** How often this request did not find what it had stored the last time. */
    private function countLostChanges(SessionHandlerInterface $handler, string $id, string $key, int $rounds, ?Atomic $ready = null): int
    {
        $ready?->add(1);
        for ($until = microtime(true) + 5; $ready !== null && $ready->get() < 4 && microtime(true) < $until;) {
            usleep(100);
        }
        if ($ready !== null && $ready->get() < 4) {
            return 1_000_000; // the others did not start in time: what follows would prove nothing
        }
        $lost = 0;
        for ($round = 1; $round <= $rounds; $round++) {
            $session = $this->open($id, $handler);
            if ($session->get($key, 0) !== $round - 1) {
                $lost++;
            }
            $session->set($key, $round);
            $session->save();
        }

        return $lost;
    }

    /** @param \Closure(SessionHandlerInterface): void $case */
    private function on(string $store, \Closure $case): void
    {
        if ($store !== 'redis') {
            $case($store === 'table'
                ? new SwooleTableSessionHandler($this->table(), SwooleSessionTableHolder::createLocks())
                : self::plain());

            return;
        }

        $config = self::redisConfig(self::reachableRedisHost());
        $ran = false;
        $failure = null;
        Coroutine\run(function () use ($config, $case, &$ran, &$failure): void {
            $handler = new RedisSessionHandler(new RedisConnectionPool(1, $config));
            try {
                $case($handler);
                $ran = true;
            } catch (\Throwable $e) {
                $failure = $e;
            } finally {
                $this->forget($handler);
            }
        });
        if ($failure !== null) {
            throw $failure;
        }
        self::assertTrue($ran);
    }

    private function open(string $id, SessionHandlerInterface $handler): Session
    {
        return Session::open($id, $handler, 'semitexa_session', self::LIFETIME);
    }

    /**
     * A session some browser holds.
     *
     * @param array<string, mixed> $data
     */
    private function held(SessionHandlerInterface $handler, array $data): string
    {
        $id = $this->ids[] = Session::generateId();
        $handler->write($id, $data, 600);

        return $id;
    }

    private function forget(SessionHandlerInterface $handler): void
    {
        foreach ($this->ids as $id) {
            $handler->destroy($id);
        }
        $this->ids = [];
    }

    /**
     * The stored session with its keys in this order, and any other key after
     * them: the order they came in is nobody's promise.
     *
     * @param array<string, mixed> $stored
     * @param list<string> $keys
     * @return array<string, mixed>
     */
    private function byKey(array $stored, array $keys): array
    {
        return array_replace(array_intersect_key(array_flip($keys), $stored), $stored);
    }

    private function table(): Table
    {
        $table = new Table(64);
        $table->column('data', Table::TYPE_STRING, 1024);
        $table->column('expires_at', Table::TYPE_INT, 8);
        $table->create();

        return $table;
    }

    private static function plain(): SessionHandlerInterface
    {
        return new class implements SessionHandlerInterface {
            /** @var array<string, array<string, mixed>> */
            private array $rows = [];

            public function read(string $sessionId): array
            {
                return $this->rows[$sessionId] ?? [];
            }

            public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void
            {
                $this->rows[$sessionId] = $data;
            }

            public function destroy(string $sessionId): void
            {
                unset($this->rows[$sessionId]);
            }
        };
    }
}
