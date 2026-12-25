<?php

declare(strict_types=1);

namespace Semitexa\Core\Session;

/**
 * What one request changes in its session: the keys it sets and removes, the messages it leaves and takes.
 *
 * The requests of one browser run side by side, and each read the session as
 * it was when it began. Saved whole, the one that ended last put back what it
 * had read: a value or a message another request had stored meanwhile was
 * gone, without a word (tk-session-save-puts-back-what-it-read). So a request
 * saves its changes, over what the store holds by then ({@see over()}).
 *
 * Kept by key. Of two requests that change the same key the later save has the
 * word, for the whole value: what is under a key is not merged.
 *
 * @internal
 */
final class SessionChanges
{
    /** The key a stored session keeps its messages under. Every saved session has it, also with none. */
    public const string MESSAGES = '__flash__';

    /** @var array<string, mixed> */
    private array $set = [];
    /** @var array<string, true> */
    private array $removed = [];
    /** @var array<string, mixed> the messages left for a later request */
    private array $left = [];
    /** @var array<string, mixed> the messages taken, each by its {@see mark()} */
    private array $taken = [];
    private bool $cleared = false;

    public function set(string $key, mixed $value): void
    {
        $this->set[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->set[$key]);
        $this->removed[$key] = true;
    }

    /** Everything goes, whoever stored it, but what is set after this. */
    public function clear(): void
    {
        $this->cleared = true;
        $this->set = $this->removed = $this->left = $this->taken = [];
    }

    public function leaveMessage(string $key, mixed $message): void
    {
        $this->left[$key] = $message;
    }

    public function takeMessage(string $key, mixed $message): void
    {
        $this->taken[$key] = self::mark($message);
    }

    public function none(): bool
    {
        return !$this->cleared && $this->set === [] && $this->removed === [] && $this->left === [] && $this->taken === [];
    }

    /**
     * What the store is to hold: what it holds, with these changes over it.
     *
     * @param array<string, mixed> $held
     * @return array<string, mixed>
     */
    public function over(array $held): array
    {
        $held = $this->cleared ? [] : $held;
        $messages = is_array($held[self::MESSAGES] ?? null) ? $held[self::MESSAGES] : [];
        foreach ($this->taken as $key => $mark) {
            // Only the one that was read: another one left there since is still to be shown.
            if (array_key_exists($key, $messages) && self::mark($messages[$key]) === $mark) {
                unset($messages[$key]);
            }
        }

        $data = array_replace(array_diff_key($held, $this->removed, [self::MESSAGES => true]), $this->set);
        $data[self::MESSAGES] = array_replace($messages, $this->left);

        return $data;
    }

    /** Whether two reads of the store gave the same. */
    public static function same(mixed $read, mixed $other): bool
    {
        return self::mark($read) === self::mark($other);
    }

    /**
     * What a value is known by: its text. A handler may give objects (one that
     * stores with serialize()). Those of two reads are never identical, and the
     * page may change the one it was given. What serialize() refuses, a
     * closure, is known by itself.
     */
    private static function mark(mixed $value): mixed
    {
        try {
            return serialize($value);
        } catch (\Throwable) {
            return $value;
        }
    }
}
