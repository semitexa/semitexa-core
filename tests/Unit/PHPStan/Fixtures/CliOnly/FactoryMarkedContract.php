<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

interface FactoryMarkedContract
{
    public function getDefault(): MarkedContract;
}
