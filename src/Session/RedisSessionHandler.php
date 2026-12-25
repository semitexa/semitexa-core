<?php

declare(strict_types=1);

namespace Semitexa\Core\Session;

use Semitexa\Core\Redis\RedisConnectionPool;

/**
 * Reads/writes session data to Redis via a coroutine-safe connection pool.
 *
 * Each operation borrows a connection from the pool and returns it immediately
 * after the command completes. This prevents protocol interleaving under
 * concurrent Swoole coroutines.
 */
final class RedisSessionHandler implements HeldSessionWriterInterface
{
    private const DEFAULT_LIFETIME = 3600;
    private const KEY_PREFIX = 'semitexa_session:';

    /**
     * SET (with the lifetime ARGV[3], when above 0) while the key holds the
     * bytes of ARGV[1]; otherwise the bytes it holds, '' for none. Redis runs
     * a script whole, so no write of another request lands between the
     * comparison and the SET.
     */
    private const REPLACE_IF_SAME = <<<'LUA'
        local held = redis.call('GET', KEYS[1])
        if held ~= ARGV[1] then return held or '' end
        if tonumber(ARGV[3]) > 0 then
            redis.call('SETEX', KEYS[1], ARGV[3], ARGV[2])
        else
            redis.call('SET', KEYS[1], ARGV[2])
        end
        return 1
        LUA;

    /** A new lifetime (none at all for 0) for whatever the key holds, unless that is nothing or ARGV[1]. */
    private const PROLONG_IF_HELD = <<<'LUA'
        local held = redis.call('GET', KEYS[1])
        if (not held) or held == '' or held == ARGV[1] then return 0 end
        if tonumber(ARGV[2]) > 0 then
            redis.call('EXPIRE', KEYS[1], ARGV[2])
        else
            redis.call('PERSIST', KEYS[1])
        end
        return 1
        LUA;

    private RedisConnectionPool $pool;

    public function __construct(RedisConnectionPool $pool)
    {
        $this->pool = $pool;
    }

    public function read(string $sessionId): array
    {
        $key = self::KEY_PREFIX . $sessionId;

        // A GET is safe to repeat: one dead socket must not make the visitor a guest.
        $raw = $this->pool->withIdempotentRead(
            static fn ($redis): mixed => $redis->get($key)
        );

        return self::decode($raw);
    }

    public function write(string $sessionId, array $data, int $lifetimeSeconds = self::DEFAULT_LIFETIME): void
    {
        $key = self::KEY_PREFIX . $sessionId;
        $raw = self::encode($data);

        if ($lifetimeSeconds > 0) {
            $this->pool->withConnection(
                static fn ($redis): mixed => $redis->setex($key, $lifetimeSeconds, $raw)
            );
        } else {
            $this->pool->withConnection(
                static fn ($redis): mixed => $redis->set($key, $raw)
            );
        }
    }

    /**
     * One script, so atomic. It compares bytes, and $expected is what read()
     * made of them. Encoded again that is the same bytes, but for a few values
     * that are read as something written in another way: `{}` as [], -0.0 as 0.
     * The script answers with what it found, and when that reads as $expected
     * the second try names those bytes.
     */
    public function replaceIfSame(string $sessionId, array $expected, array $data, int $lifetimeSeconds): ?array
    {
        $key = self::KEY_PREFIX . $sessionId;
        $raw = self::encode($data);
        $lifetime = (string) max(0, $lifetimeSeconds);
        $replace = fn (string $same): mixed => $this->pool->withConnection(
            static fn ($redis): mixed => $redis->eval(self::REPLACE_IF_SAME, 1, $key, $same, $raw, $lifetime)
        );

        $answer = $replace(self::encode($expected));
        if (is_string($answer) && $answer !== '' && self::decode($answer) === $expected) {
            $answer = $replace($answer);
        }

        return $answer === 1 ? null : self::decode($answer);
    }

    /** One script, so atomic. $unless is compared as the bytes write() stores for it: both go through {@see encode()}. */
    public function prolongIfHeld(string $sessionId, int $lifetimeSeconds, array $unless): bool
    {
        $key = self::KEY_PREFIX . $sessionId;
        $unlessRaw = self::encode($unless);

        return $this->pool->withConnection(
            static fn ($redis): mixed => $redis->eval(self::PROLONG_IF_HELD, 1, $key, $unlessRaw, (string) max(0, $lifetimeSeconds))
        ) === 1;
    }

    /** @return array<string, mixed> */
    private static function decode(mixed $raw): array
    {
        /** @var array<string, mixed>|scalar|null $data */
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;

        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $data */
    private static function encode(array $data): string
    {
        return json_encode(
            $data,
            \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    public function destroy(string $sessionId): void
    {
        $this->pool->withConnection(
            static fn ($redis): mixed => $redis->del(self::KEY_PREFIX . $sessionId)
        );
    }
}
