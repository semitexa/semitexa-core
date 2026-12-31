<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

final class AsksWhetherThereIsPcntl
{
    public function stop(\Closure $stop): void
    {
        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, $stop);
        }
    }
}
