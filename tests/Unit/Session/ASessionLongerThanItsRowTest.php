<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Environment;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionStoreFullException;
use Semitexa\Core\Session\SwooleSessionTableHolder;
use Semitexa\Core\Session\SwooleTableSessionHandler;
use Swoole\Table;

/**
 * tk-session-longer-than-its-row-is-lost. Swoole cuts a string longer than its column and answers that it is set:
 * a session that outgrew its row was stored as half a JSON, the next request read nothing, and the visitor was
 * signed out. It is refused, and the row keeps the session it held.
 */
#[RequiresPhpExtension('swoole')]
final class ASessionLongerThanItsRowTest extends TestCase
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const ROW = 160;

    private string|false $rowBefore = false;

    private Table $table;

    private SwooleTableSessionHandler $handler;

    protected function setUp(): void
    {
        $this->rowBefore = getenv('SWOOLE_SESSION_MAX_BYTES');
        putenv('SWOOLE_SESSION_MAX_BYTES=' . self::ROW);
        $this->table = SwooleSessionTableHolder::createTable(Environment::create());
        $this->handler = new SwooleTableSessionHandler($this->table, SwooleSessionTableHolder::createLocks(1));
    }

    protected function tearDown(): void
    {
        putenv($this->rowBefore === false ? 'SWOOLE_SESSION_MAX_BYTES' : 'SWOOLE_SESSION_MAX_BYTES=' . $this->rowBefore);
    }

    #[Test]
    public function a_session_as_long_as_its_row_is_kept_and_one_byte_more_is_refused(): void
    {
        $longest = self::session(self::ROW);
        $this->handler->write(self::ID, $longest, 600);
        self::assertSame($longest, $this->handler->read(self::ID));
        self::assertNull($this->handler->replaceIfSame(self::ID, $longest, $longest, 600));
        $row = $this->table->get(self::ID);

        $longer = self::session(self::ROW + 1);
        $said = 'A session of 161 bytes does not fit its row in the session table (160 bytes) and was not stored: what this request changed in it is lost, what it held before stays. '
            . 'Its largest keys, in bytes: cart 132, __flash__ 14, user_id 11. Keep less in it, raise SWOOLE_SESSION_MAX_BYTES or configure Redis (REDIS_HOST).';
        self::assertSame($said, self::refusal(fn () => $this->handler->replaceIfSame(self::ID, $longest, $longer, 1200)));
        self::assertSame($said, self::refusal(fn () => $this->handler->write(self::ID, $longer, 1200)));
        self::assertSame($said, self::refusal(fn () => $this->handler->write(str_repeat('b', 32), $longer, 1200)));

        self::assertSame($row, $this->table->get(self::ID), 'the row is as it was, its expiry too');
        self::assertSame(1, $this->table->count(), 'and no other was made');

        self::assertSame($longest, $this->handler->replaceIfSame(self::ID, ['user_id' => 7], $longer, 1200), 'over what another request stored it is not written, so not refused');
        self::assertSame([], $this->handler->replaceIfSame(str_repeat('b', 32), [], $longer, 1200), 'nor under an id that is no session');
    }

    /** A name may be as long as the session; the log line is not. */
    #[Test]
    public function a_long_key_is_named_by_its_beginning(): void
    {
        $said = self::refusal(fn () => $this->handler->write(self::ID, [str_repeat('k', 300) => 1, '__flash__' => []], 600));

        self::assertStringContainsString('in bytes: ' . str_repeat('k', 40) . ' 304, __flash__ 14. ', $said);
    }

    /** What each of two requests adds fits, both together do not: the second is told so, and the first is kept. */
    #[Test]
    public function two_requests_that_fit_only_one_by_one_do_not_lose_the_session(): void
    {
        $this->handler->write(self::ID, ['user_id' => 7, '__flash__' => []], 600);
        $one = Session::open(self::ID, $this->handler, 'semitexa_session', 1800);
        $other = Session::open(self::ID, $this->handler, 'semitexa_session', 1800);
        $one->set('cart', str_repeat('a', 80));
        $other->set('filter', str_repeat('b', 80));

        $one->save();
        self::assertStringStartsWith('A session of ', self::refusal(static fn () => $other->save()));

        self::assertSame(['user_id' => 7, 'cart' => str_repeat('a', 80), '__flash__' => []], $this->handler->read(self::ID));
        self::assertFalse($other->isOnRetiredId(), 'its id is still a session: the browser keeps its cookie');
    }

    /** What another request took out counts: what is too long over the session this one read may fit over the one there is. */
    #[Test]
    public function a_change_that_fits_over_what_is_stored_by_now_is_stored(): void
    {
        $this->handler->write(self::ID, ['cart' => str_repeat('a', 100), '__flash__' => []], 600);
        $adds = Session::open(self::ID, $this->handler, 'semitexa_session', 1800);
        $empties = Session::open(self::ID, $this->handler, 'semitexa_session', 1800);
        $empties->remove('cart');
        $empties->save();
        $adds->set('filter', str_repeat('b', 100));

        $adds->save();

        self::assertSame(['filter' => str_repeat('b', 100), '__flash__' => []], $this->handler->read(self::ID));
    }

    /** A sign-in moves the session under a new id. When it does not fit there, the old one is still a session. */
    #[Test]
    public function a_session_that_does_not_fit_under_its_new_id_stays_under_the_old_one(): void
    {
        $this->handler->write(self::ID, ['step' => 1, '__flash__' => []], 600);
        $row = $this->table->get(self::ID);
        $signIn = Session::open(self::ID, $this->handler, 'semitexa_session', 1800);
        $signIn->regenerate();
        $signIn->set('user', str_repeat('u', self::ROW));

        self::assertStringStartsWith('A session of ', self::refusal(static fn () => $signIn->save()));

        self::assertSame($row, $this->table->get(self::ID));
        self::assertSame(1, $this->table->count());
    }

    /**
     * The sign-in wrote its session under the new id, and by the time it retires the old one another request made
     * that longer: both together do not fit. No cookie names the new id, so nothing is left under it.
     */
    #[Test]
    public function nothing_stays_under_a_new_id_the_session_outgrew_while_it_moved(): void
    {
        $this->handler->write(self::ID, ['step' => 1, '__flash__' => []], 600);
        $signIn = Session::open(self::ID, $this->handler, 'semitexa_session', 1800);
        $signIn->regenerate();
        $signIn->set('user', str_repeat('u', 30));
        $longer = Session::open(self::ID, $this->handler, 'semitexa_session', 1800);
        $longer->set('cart', str_repeat('a', 80));
        $longer->save();

        // 153 bytes under the new id at first, which fit; these are the ones with the basket.
        self::assertStringStartsWith('A session of 243 bytes does not fit its row in the session table (160 bytes)', self::refusal(static fn () => $signIn->save()));

        self::assertSame(['step' => 1, 'cart' => str_repeat('a', 80), '__flash__' => []], $this->handler->read(self::ID));
        self::assertSame(1, $this->table->count());
    }

    /**
     * A session whose JSON is this long.
     *
     * @return array<string, mixed>
     */
    private static function session(int $bytes): array
    {
        $session = ['user_id' => 7, 'cart' => '', '__flash__' => []];

        return ['cart' => str_repeat('a', $bytes - strlen(json_encode($session, JSON_THROW_ON_ERROR)))] + $session;
    }

    private static function refusal(\Closure $save): string
    {
        try {
            $save();
        } catch (SessionStoreFullException $e) {
            return $e->getMessage();
        }

        return 'it was stored';
    }
}
