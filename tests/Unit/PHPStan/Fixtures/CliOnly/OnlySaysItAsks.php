<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

final class OnlySaysItAsks
{
    public function stop(): void
    {
        // function_exists('pcntl_alarm') is what this should ask.
        echo "Use extension_loaded('pcntl') first";
        pcntl_alarm(0);
    }
}
