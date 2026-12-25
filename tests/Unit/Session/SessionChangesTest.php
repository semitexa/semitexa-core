<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Session\SessionChanges;

/** What a request changed, laid over what the store holds by the time it saves (tk-session-save-puts-back-what-it-read). */
final class SessionChangesTest extends TestCase
{
    private const HELD = ['user_id' => 7, 'cart' => ['a'], '__flash__' => ['notice' => 'Saved', 'hint' => 'Look']];

    #[Test]
    public function what_the_request_did_not_change_stays_as_the_store_holds_it(): void
    {
        self::assertSame(self::HELD, (new SessionChanges())->over(self::HELD));
    }

    #[Test]
    public function keys_are_set_and_removed_and_a_key_is_replaced_whole(): void
    {
        $changes = new SessionChanges();
        $changes->set('cart', ['b']);
        $changes->set('theme', 'dark');
        $changes->remove('user_id');
        $changes->remove('never_there');

        self::assertSame(
            ['cart' => ['b'], 'theme' => 'dark', '__flash__' => ['notice' => 'Saved', 'hint' => 'Look']],
            $changes->over(self::HELD),
        );
    }

    /** Not merged inside: a basket of one thing after a basket of two holds one. */
    #[Test]
    public function what_is_under_a_key_is_replaced_not_merged(): void
    {
        $changes = new SessionChanges();
        $changes->set('cart', ['b']);
        $changes->set('filter', []);

        self::assertSame(
            ['cart' => ['b'], 'filter' => [], '__flash__' => []],
            $changes->over(['cart' => ['a', 'c'], 'filter' => ['q' => 'red', 'page' => 2], '__flash__' => []]),
        );
    }

    /** The last word on a key is what counts, in both orders. */
    #[Test]
    public function a_key_set_and_removed_is_gone_and_one_removed_and_set_is_there(): void
    {
        $changes = new SessionChanges();
        $changes->set('cart', ['b']);
        $changes->remove('cart');
        $changes->remove('user_id');
        $changes->set('user_id', 8);

        self::assertSame(
            ['user_id' => 8, '__flash__' => ['notice' => 'Saved', 'hint' => 'Look']],
            $changes->over(self::HELD),
        );
    }

    /** A null is a value: the key is there, as it was before. */
    #[Test]
    public function a_key_set_to_null_is_stored(): void
    {
        $changes = new SessionChanges();
        $changes->set('cart', null);

        self::assertSame(['user_id' => 7, 'cart' => null, '__flash__' => []], $changes->over(['user_id' => 7, 'cart' => 1, '__flash__' => []]));
    }

    #[Test]
    public function a_cleared_session_holds_what_was_set_after_and_nothing_else(): void
    {
        $changes = new SessionChanges();
        $changes->set('cart', ['b']);
        $changes->leaveMessage('early', 'gone too');
        $changes->clear();
        $changes->set('theme', 'dark');
        $changes->leaveMessage('late', 'Bye');

        self::assertSame(['theme' => 'dark', '__flash__' => ['late' => 'Bye']], $changes->over(self::HELD));
    }

    #[Test]
    public function a_message_that_was_taken_is_gone_and_the_others_wait(): void
    {
        $changes = new SessionChanges();
        $changes->takeMessage('notice', 'Saved');
        $changes->leaveMessage('error', 'Try again');

        self::assertSame(['hint' => 'Look', 'error' => 'Try again'], $changes->over(self::HELD)['__flash__']);
    }

    /** Taken here, and meanwhile another request left a new one under the same name: that one is still to be shown. */
    #[Test]
    public function only_the_message_that_was_read_is_taken(): void
    {
        $changes = new SessionChanges();
        $changes->takeMessage('notice', 'Saved');

        self::assertSame(['notice' => 'Deleted'], $changes->over(['__flash__' => ['notice' => 'Deleted']])['__flash__']);

        $changes->takeMessage('count', '10');
        self::assertSame(['count' => 10], $changes->over(['__flash__' => ['count' => 10]])['__flash__'], 'a like one is another one');
        self::assertSame([], $changes->over(['__flash__' => ['count' => '10']])['__flash__']);
    }

    /** A handler that stores with serialize() gives an object anew at every read. */
    #[Test]
    public function a_message_that_is_an_object_is_taken_as_well_and_another_one_waits(): void
    {
        $changes = new SessionChanges();
        $changes->takeMessage('notice', new \ArrayObject(['Saved']));

        self::assertSame([], $changes->over(['__flash__' => ['notice' => new \ArrayObject(['Saved'])]])['__flash__']);
        $another = new \ArrayObject(['Deleted']);
        self::assertSame(['notice' => $another], $changes->over(['__flash__' => ['notice' => $another]])['__flash__']);
    }

    /** The page has the object it was given, and may change it. The message it took is the one the store gave. */
    #[Test]
    public function a_message_is_taken_as_it_was_read(): void
    {
        $message = new \ArrayObject(['Saved']);
        $changes = new SessionChanges();
        $changes->takeMessage('notice', $message);
        $message->append('processed');

        self::assertSame([], $changes->over(['__flash__' => ['notice' => new \ArrayObject(['Saved'])]])['__flash__']);
        self::assertSame(['notice' => $message], $changes->over(['__flash__' => ['notice' => $message]])['__flash__'], 'this one was left by somebody since');
    }

    /** The request that shows a message may leave the next one under the same name, the same words included. */
    #[Test]
    public function a_message_taken_and_left_again_is_there(): void
    {
        $changes = new SessionChanges();
        $changes->takeMessage('notice', 'Saved');
        $changes->leaveMessage('notice', 'Saved');

        self::assertSame(['notice' => 'Saved'], $changes->over(['__flash__' => ['notice' => 'Saved']])['__flash__']);
    }

    /** An empty read is an id the store does not know (Session::open()), so a stored session is never an empty array. */
    #[Test]
    public function a_stored_session_always_has_the_key_of_its_messages(): void
    {
        self::assertSame(['__flash__' => []], (new SessionChanges())->over([]));
        self::assertSame(['user_id' => 7, '__flash__' => []], (new SessionChanges())->over(['user_id' => 7]));
        self::assertSame(['__flash__' => []], (new SessionChanges())->over(['__flash__' => 'not a list of messages']));
    }

    /** @return iterable<string, array{\Closure(SessionChanges): void}> */
    public static function changes(): iterable
    {
        yield 'a key set' => [static fn (SessionChanges $c) => $c->set('a', 1)];
        yield 'a key removed' => [static fn (SessionChanges $c) => $c->remove('a')];
        yield 'everything cleared' => [static fn (SessionChanges $c) => $c->clear()];
        yield 'a message left' => [static fn (SessionChanges $c) => $c->leaveMessage('a', 'b')];
        yield 'a message taken' => [static fn (SessionChanges $c) => $c->takeMessage('a', 'b')];
    }

    /** @param \Closure(SessionChanges): void $change */
    #[Test]
    #[DataProvider('changes')]
    public function a_request_changed_nothing_until_it_changes_something(\Closure $change): void
    {
        $changes = new SessionChanges();
        self::assertTrue($changes->none());

        $change($changes);

        self::assertFalse($changes->none());
    }
}
