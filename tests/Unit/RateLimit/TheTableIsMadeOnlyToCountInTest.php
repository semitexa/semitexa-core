<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\RateLimit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Container\SemitexaContainer;
use Semitexa\Core\Environment;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;
use Semitexa\Core\RateLimit\CreateRateLimitTableListener;
use Semitexa\Core\RateLimit\InMemoryRateLimitStore;
use Semitexa\Core\RateLimit\InstallRateLimitStoreListener;
use Semitexa\Core\RateLimit\RateLimitStorage;
use Semitexa\Core\RateLimit\RateLimitStoreChoice;
use Semitexa\Core\RateLimit\SwooleTableRateLimitStore;
use Semitexa\Core\Server\Lifecycle\ServerBootstrapState;
use Semitexa\Core\Server\Lifecycle\ServerLifecycleContext;
use Semitexa\Core\Tests\Support\StaticState;

/** A table takes its memory when it is made, 8 MB for the usual 65536 rows: a server that counts in Redis has none. */
#[RequiresPhpExtension('swoole')]
final class TheTableIsMadeOnlyToCountInTest extends TestCase
{
    private const array KEYS = ['RATE_LIMIT_STORE', 'REDIS_HOST', 'RATE_LIMIT_TABLE_SIZE'];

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

    /** @return iterable<string, array{string, string, bool}> */
    public static function settings(): iterable
    {
        yield 'auto beside Redis' => ['auto', 'redis', false];
        yield 'nothing set, beside Redis' => ['', 'redis', false];
        yield 'auto without Redis' => ['auto', '', true];
        yield 'a table asked for, beside Redis' => ['table', 'redis', true];
        yield 'Redis asked for' => ['redis', 'redis', false];
        yield 'each worker alone' => ['memory', '', false];
    }

    #[Test]
    #[DataProvider('settings')]
    public function the_table_is_made_when_the_workers_will_count_in_it(string $store, string $redisHost, bool $made): void
    {
        putenv("RATE_LIMIT_STORE={$store}");
        putenv("REDIS_HOST={$redisHost}");
        putenv('RATE_LIMIT_TABLE_SIZE=1024');
        $state = new ServerBootstrapState();

        (new CreateRateLimitTableListener())->handle(new ServerLifecycleContext(
            server: null,
            workerId: null,
            environment: Environment::create(),
            bootstrapState: $state,
        ));

        $table = $state->get(RateLimitStoreChoice::TABLE_STATE_KEY);
        self::assertSame($made, $table instanceof SwooleTableRateLimitStore);
    }
    /** The master made its table by the settings it began with; server:reload brings the workers newer ones. */
    #[Test]
    public function a_worker_that_wants_a_table_nobody_made_says_so(): void
    {
        putenv('RATE_LIMIT_STORE=auto');
        putenv('REDIS_HOST=');
        $storage = new RateLimitStorage();
        $container = new SemitexaContainer();
        $container->set(RateLimitStorage::class, $storage);
        $log = $this->createMock(LoggerInterface::class);
        $log->expects(self::once())->method('warning')->with(self::stringContains('until it is restarted, each worker counts the limits alone'));
        $before = StaticState::snapshot(StaticLoggerBridge::class);
        StaticLoggerBridge::set($log);
        try {
            (new InstallRateLimitStoreListener())->handle(new ServerLifecycleContext(
                server: null,
                workerId: 0,
                environment: Environment::create(),
                bootstrapState: new ServerBootstrapState(),
                container: $container,
            ));
        } finally {
            StaticState::restore($before);
        }

        self::assertInstanceOf(InMemoryRateLimitStore::class, $storage->store());
    }
}
