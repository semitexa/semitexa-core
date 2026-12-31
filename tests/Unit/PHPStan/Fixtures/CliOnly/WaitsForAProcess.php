<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

trait WaitsForAProcess
{
    public function wait(): void
    {
        exec('sleep 1');
        if (function_exists('pcntl_signal_dispatch')) {
            pcntl_signal_dispatch();
        }
    }
}
