<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

trait AlarmsWhereItCan
{
    private bool $alarms = false;

    public function start(): void
    {
        $this->alarms = \extension_loaded('pcntl');
    }

    public function stop(): void
    {
        if ($this->alarms) {
            pcntl_alarm(0);
        }
    }
}
