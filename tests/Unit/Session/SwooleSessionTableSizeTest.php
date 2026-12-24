<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Environment;
use Semitexa\Core\Session\SwooleSessionTableHolder;
use Semitexa\Core\Session\SwooleTableSessionHandler;

/** Every row costs a page of memory from the start, and with Redis no session is kept in the table. */
final class SwooleSessionTableSizeTest extends TestCase
{
    private const array KEYS = ['SWOOLE_SESSION_TABLE_SIZE', 'REDIS_HOST'];

    /** @var array<string, string|false> */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (self::KEYS as $key) {
            $this->before[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->before as $key => $value) {
            putenv($value === false ? $key : "{$key}={$value}");
        }
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function servers(): iterable
    {
        yield 'the only store' => ['4096', '', 4096];
        yield 'Redis is the store' => ['', 'redis', 64];
        yield 'a size given by hand stays' => ['2048', 'redis', 2048];
    }

    #[Test]
    #[DataProvider('servers')]
    public function the_table_is_small_where_redis_keeps_the_sessions(string $size, string $redis, int $rows): void
    {
        putenv("SWOOLE_SESSION_TABLE_SIZE={$size}");
        putenv("REDIS_HOST={$redis}");
        $table = SwooleSessionTableHolder::createTable(Environment::create());

        self::assertSame($rows, $table->getSize());
        $sessions = new SwooleTableSessionHandler($table);
        $sessions->write('an-id', ['user' => 'u1'], 60);
        self::assertSame(['user' => 'u1'], $sessions->read('an-id'));
    }
}
