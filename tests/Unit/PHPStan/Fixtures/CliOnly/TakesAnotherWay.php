<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\InjectAsFactory;
use Semitexa\Core\Attribute\InjectAsReadonly;

final class TakesAnotherWay
{
    #[InjectAsFactory]
    protected FactoryMarkedContract $contracts;

    #[InjectAsReadonly]
    protected Renderer|null $renderer = null;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    /** @return list<mixed> */
    public function handle(): array
    {
        return [
            \Swoole\Coroutine\System::exec('ls'),
            \Swoole\Coroutine::exec('ls'),
            new \Swoole\Process(static fn (): bool => true),
            new \Symfony\Component\Process\PhpProcess('<?php'),
            $this->container->resolve(Renderer::class),
            \Swoole\Coroutine::getCid(),
            passthru('one of its own'),
        ];
    }
}

function passthru(string $what): string
{
    return $what;
}
