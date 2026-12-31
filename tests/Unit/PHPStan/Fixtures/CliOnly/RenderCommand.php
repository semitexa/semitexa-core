<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use Semitexa\Core\Attribute\InjectAsReadonly;
use Symfony\Component\Console\Command\Command;

final class RenderCommand extends Command
{
    #[InjectAsReadonly]
    protected Renderer $renderer;

    public function handle(): void
    {
        exec('ls');
        pcntl_fork();
    }
}
