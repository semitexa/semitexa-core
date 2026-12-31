<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use Semitexa\Core\Attribute\CliOnly;

#[CliOnly]
interface MarkedContract {}
