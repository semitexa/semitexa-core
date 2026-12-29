<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Discovery\BootWarning;
use Semitexa\Core\Tests\Support\StaticState;

/** tk-boot-warnings-are-compared-one-by-one: a start keeps the messages by themselves, not to read all its warnings for each new one. */
final class BootWarningSaidOnceTest extends TestCase
{
    #[Test]
    public function a_message_is_said_once_in_a_start_whoever_said_it_first(): void
    {
        $start = new BootDiagnostics();
        $start->invalidUsage('Routes', 'one');
        $start->skip('Routes', 'two');
        foreach (['one', 'two', 'three', '4', '4', 'three'] as $message) {
            $start->skipOnce('ClassDiscovery', $message);
        }

        self::assertSame(
            ['[Routes] one', '[Routes] two', '[ClassDiscovery] three', '[ClassDiscovery] 4'],
            array_map(static fn (BootWarning $said): string => "[{$said->component}] {$said->message}", $start->getWarnings()),
        );
    }

    #[Test]
    public function the_next_start_says_it_again(): void
    {
        $before = StaticState::snapshot(BootDiagnostics::class);
        try {
            BootDiagnostics::begin();
            BootDiagnostics::current()->skip('Routes', 'of the first start');
            BootDiagnostics::current()->skipOnce('ClassDiscovery', 'one');
            BootDiagnostics::begin();
            BootDiagnostics::current()->skipOnce('ClassDiscovery', 'one');

            self::assertSame(['one'], array_map(static fn (BootWarning $said): string => $said->message, BootDiagnostics::current()->getWarnings()));
        } finally {
            StaticState::restore($before);
        }
    }

    /** Whoever says it without asking says it as often as it is so. */
    #[Test]
    public function what_is_not_asked_once_is_said_each_time(): void
    {
        $start = new BootDiagnostics();
        $start->skipOnce('ClassDiscovery', 'one');
        $start->skip('ClassDiscovery', 'one');

        self::assertCount(2, $start->getWarnings());
    }
}
