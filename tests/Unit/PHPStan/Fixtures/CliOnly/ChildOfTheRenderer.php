<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

final class ChildOfTheRenderer extends Renderer
{
    public function size(string $file): int
    {
        return (new \Imagick($file))->getImageWidth();
    }
}
