<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Server;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Server\ShadowCapacity;

final class ShadowCapacityTest extends TestCase
{
    private string|false $previous = false;

    protected function setUp(): void
    {
        $this->previous = getenv('SHADOW_MAX_CONCURRENT');
        self::assertSame(0, ShadowCapacity::inFlight(), 'no place is held before the test');
    }

    protected function tearDown(): void
    {
        while (ShadowCapacity::inFlight() > 0) {
            ShadowCapacity::leave();
        }
        putenv($this->previous === false ? 'SHADOW_MAX_CONCURRENT' : 'SHADOW_MAX_CONCURRENT=' . $this->previous);
    }

    #[Test]
    public function coroutines_past_the_cap_are_refused_and_places_come_back(): void
    {
        putenv('SHADOW_MAX_CONCURRENT=2');
        $served = 0;
        $refused = 0;

        \Swoole\Coroutine\run(static function () use (&$served, &$refused): void {
            for ($i = 0; $i < 5; $i++) {
                \Swoole\Coroutine::create(static function () use (&$served, &$refused): void {
                    if (!ShadowCapacity::enter()) {
                        $refused++;

                        return;
                    }
                    try {
                        \Swoole\Coroutine::sleep(0.05);
                        $served++;
                    } finally {
                        ShadowCapacity::leave();
                    }
                });
            }
        });

        self::assertSame(2, $served);
        self::assertSame(3, $refused);
        self::assertSame(0, ShadowCapacity::inFlight());
        self::assertTrue(ShadowCapacity::enter(), 'a place is free again once they finish');
    }

    #[Test]
    public function no_value_or_a_bad_one_is_no_cap(): void
    {
        foreach (['', '0', '-3', '2x', '1.5'] as $value) {
            putenv('SHADOW_MAX_CONCURRENT=' . $value);
            self::assertSame(0, ShadowCapacity::cap(), $value);
        }
        putenv('SHADOW_MAX_CONCURRENT=64');
        self::assertSame(64, ShadowCapacity::cap());

        // Unset in the process falls back to the project's env files, which may
        // set it; for "unset" they are held empty, then put back.
        $envFiles = new \ReflectionProperty(\Semitexa\Core\Support\EnvFileCache::class, 'values');
        $parsed = $envFiles->getValue();
        try {
            putenv('SHADOW_MAX_CONCURRENT');
            $envFiles->setValue(null, []);
            self::assertSame(0, ShadowCapacity::cap());
            for ($i = 0; $i < 100; $i++) {
                self::assertTrue(ShadowCapacity::enter());
            }
            self::assertSame(100, ShadowCapacity::inFlight());
        } finally {
            $envFiles->setValue(null, $parsed);
        }
    }
}
