<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

enum AsksForTheExtension
{
    case Alarm;

    public function start(): void
    {
        if (extension_loaded('pcntl')) {
            pcntl_alarm(5);
        }
    }

    public function stop(): void
    {
        pcntl_signal_dispatch();
    }
}
