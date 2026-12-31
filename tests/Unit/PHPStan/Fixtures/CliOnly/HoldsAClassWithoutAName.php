<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

final class MakesAClassWithoutAName
{
    public function made(): object
    {
        return new class
        {
        };
    }
}

/** Looked for by its name, after the class that has none. */
final class HoldsAClassWithoutAName
{
    public function ring(): void
    {
        if (!extension_loaded('pcntl')) {
            return;
        }
        pcntl_alarm(1);
        new \Imagick();
    }
}
