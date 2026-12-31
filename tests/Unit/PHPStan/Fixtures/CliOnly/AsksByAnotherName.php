<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use function extension_loaded as hasExtension;

final class AsksByAnotherName
{
    private bool $signals = false;

    public function start(): void
    {
        $this->signals = hasExtension('pcntl');
    }

    public function stop(): void
    {
        if ($this->signals) {
            pcntl_alarm(0);
        }
    }
}
