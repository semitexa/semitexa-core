<?php

declare(strict_types=1);

namespace Semitexa\Core\Session;

/**
 * A session store that can look at what it holds under an id and change it, as
 * one step.
 *
 * Session::save() needs this for an id a browser holds, because this request
 * is not the only one that presented it. Between the request's read and its
 * save another one may have stored something of its own, which must stay, or
 * have retired the id (a sign-in, a sign-out), and a blind write would put the
 * old session back. A handler without this interface gets the same checks as a
 * read followed by a write ({@see ReadThenWriteSessionHandler}), with the gap
 * between the two.
 *
 * "Holds" is what read() means by it: an absent or expired id is not held.
 */
interface HeldSessionWriterInterface extends SessionHandlerInterface
{
    /**
     * Writes $data under $sessionId while the store holds $expected under it,
     * as read() gave it; otherwise writes nothing and answers what it holds.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $data
     * @return array<string, mixed>|null null when it wrote, else what read() would give now ([] when the id is not held)
     */
    public function replaceIfSame(string $sessionId, array $expected, array $data, int $lifetimeSeconds): ?array;

    /**
     * Gives what the store holds under $sessionId, whatever it is by now, a
     * new lifetime, unless it is $unless.
     *
     * @param array<string, mixed> $unless stored data that counts as "not held" (the retired-id marker)
     * @return bool whether the id is held
     */
    public function prolongIfHeld(string $sessionId, int $lifetimeSeconds, array $unless): bool;
}
