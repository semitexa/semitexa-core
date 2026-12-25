<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Session\ReadThenWriteSessionHandler;
use Semitexa\Core\Session\Session;
use Semitexa\Core\Session\SessionHandlerInterface;

/** The two calls of a held session's save, made of a read and a write for a handler that has nothing else. */
final class ReadThenWriteSessionHandlerTest extends TestCase
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const MARKER = ['__retired__' => 1];

    #[Test]
    public function a_session_is_replaced_only_while_it_holds_what_was_read(): void
    {
        $plain = new InMemorySessionHandler();
        $handler = new ReadThenWriteSessionHandler($plain);

        self::assertSame([], $handler->replaceIfSame(self::ID, [], ['user_id' => 7], 1800));
        self::assertSame([], $plain->store, 'an id that is not held is not created');

        $handler->write(self::ID, ['user_id' => 7], 600);
        self::assertSame(['user_id' => 7], $handler->replaceIfSame(self::ID, ['user_id' => 6], ['user_id' => 8], 1800));
        self::assertSame([[self::ID => ['user_id' => 7]], [self::ID => 600]], [$plain->store, $plain->lifetimes]);

        self::assertNull($handler->replaceIfSame(self::ID, ['user_id' => 7], ['user_id' => 8], 1800));
        self::assertSame([[self::ID => ['user_id' => 8]], [self::ID => 1800]], [$plain->store, $plain->lifetimes]);
        self::assertSame(['user_id' => 8], $handler->read(self::ID));

        $handler->destroy(self::ID);
        self::assertSame([], $plain->store);
    }

    /** A handler that keeps sessions with serialize() gives objects, new ones at every read. */
    #[Test]
    public function a_session_that_holds_an_object_is_saved(): void
    {
        $plain = new class implements SessionHandlerInterface {
            /** @var array<string, string> */
            public array $rows = [];
            public int $reads = 0;

            public function read(string $sessionId): array
            {
                $this->reads++;
                $held = unserialize($this->rows[$sessionId] ?? 'a:0:{}');

                return is_array($held) ? $held : [];
            }

            public function write(string $sessionId, array $data, int $lifetimeSeconds = 3600): void
            {
                $this->rows[$sessionId] = serialize($data);
            }

            public function destroy(string $sessionId): void
            {
                unset($this->rows[$sessionId]);
            }
        };
        $plain->write(self::ID, ['basket' => new \ArrayObject(['a']), '__flash__' => []]);

        $session = Session::open(self::ID, $plain, 'semitexa_session');
        $session->set('user_id', 7);
        $session->save();

        self::assertFalse($session->isOnRetiredId());
        self::assertSame(2, $plain->reads, 'when the session was opened, and once before it was written');
        self::assertEquals(['basket' => new \ArrayObject(['a']), 'user_id' => 7, '__flash__' => []], $plain->read(self::ID));

        // Another request put something else into the object meanwhile: that is another session than the one read.
        $late = Session::open(self::ID, $plain, 'semitexa_session');
        $plain->write(self::ID, ['basket' => new \ArrayObject(['a', 'b']), 'user_id' => 7, '__flash__' => []]);
        $late->set('user_id', 8);
        $late->save();
        self::assertEquals(['basket' => new \ArrayObject(['a', 'b']), 'user_id' => 8, '__flash__' => []], $plain->read(self::ID));

        // A message is taken as it was read, whatever the page does with it then.
        $plain->write(self::ID, ['__flash__' => ['notice' => new \ArrayObject(['Saved'])]]);
        $page = Session::open(self::ID, $plain, 'semitexa_session');
        $notice = $page->getFlash('notice');
        self::assertInstanceOf(\ArrayObject::class, $notice);
        $notice->append('processed');
        $page->save();
        self::assertSame(['__flash__' => []], $plain->read(self::ID));
    }

    /** A handler of your own may keep what serialize() refuses: such a session is compared too, not failed over it. */
    #[Test]
    public function a_session_that_holds_a_closure_is_saved_over_what_another_request_stored(): void
    {
        $plain = new InMemorySessionHandler();
        $step = static fn (): int => 1;
        $plain->write(self::ID, ['step' => $step, '__flash__' => []]);

        $late = Session::open(self::ID, $plain, 'semitexa_session');
        $plain->write(self::ID, ['step' => $step, 'cart' => 1, '__flash__' => []]);
        $late->set('user_id', 8);
        $late->save();

        self::assertSame(['step' => $step, 'cart' => 1, 'user_id' => 8, '__flash__' => []], $plain->store[self::ID]);
    }

    #[Test]
    public function a_session_is_given_a_new_lifetime_and_a_marker_or_an_unknown_id_is_not(): void
    {
        $plain = new InMemorySessionHandler();
        $handler = new ReadThenWriteSessionHandler($plain);

        self::assertFalse($handler->prolongIfHeld(self::ID, 1800, self::MARKER));
        self::assertSame([], $plain->store);

        $plain->write(self::ID, self::MARKER, 10);
        self::assertFalse($handler->prolongIfHeld(self::ID, 1800, self::MARKER));
        self::assertSame([self::ID => 10], $plain->lifetimes);

        $plain->write(self::ID, ['user_id' => 7], 600);
        self::assertTrue($handler->prolongIfHeld(self::ID, 1800, self::MARKER));
        self::assertSame([[self::ID => ['user_id' => 7]], [self::ID => 1800]], [$plain->store, $plain->lifetimes]);
    }
}
