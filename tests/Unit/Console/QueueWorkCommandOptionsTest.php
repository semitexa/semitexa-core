<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Console;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Application\Console\Command\QueueWorkCommand;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * queue:work declared --timeout but never read it (idea-queue-work-timeout-option-is-ignored):
 * a worker started with --timeout=30 ran with no time limit.
 */
final class QueueWorkCommandOptionsTest extends TestCase
{
    #[Test]
    public function a_timeout_is_refused_rather_than_accepted_and_ignored(): void
    {
        $this->expectException(InvalidOptionException::class);
        $this->expectExceptionMessage('"--timeout" option does not exist');

        (new CommandTester(new QueueWorkCommand()))->execute(['--timeout' => '30']);
    }
}
