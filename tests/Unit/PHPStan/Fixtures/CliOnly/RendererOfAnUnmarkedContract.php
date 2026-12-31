<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use Semitexa\Core\Attribute\CliOnly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;

#[CliOnly]
#[SatisfiesServiceContract(of: HeavyContract::class)]
final class RendererOfAnUnmarkedContract implements HeavyContract
{
    public function draw(): string
    {
        return '';
    }
}
