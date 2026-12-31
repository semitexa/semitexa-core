<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use Semitexa\Core\Attribute\CliOnly;
use Semitexa\Core\Attribute\SatisfiesServiceContract;

#[CliOnly]
#[SatisfiesServiceContract(of: MarkedContract::class)]
class Renderer implements MarkedContract
{
    use WaitsForAProcess;

    public const KEY = 'renderer';

    public function draw(string $file): string
    {
        $image = new \Imagick($file);
        exec('convert');

        return $image->getImageBlob();
    }

    public static function version(): string
    {
        return '';
    }
}
