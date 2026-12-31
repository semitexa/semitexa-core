<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

final class KeepsTheAnswer
{
    private bool $armed = false;

    public function start(): void
    {
        if (!function_exists('pcntl_alarm')) {
            return;
        }
        $this->armed = true;
        pcntl_alarm(5);
    }

    public function stop(): void
    {
        if ($this->armed) {
            pcntl_alarm(0);
        }
    }
}
