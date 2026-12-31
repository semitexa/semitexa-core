<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use Psr\Container\ContainerInterface;
use Semitexa\Core\Attribute\InjectAsFactory;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Container\ContractFactoryInterface;

final class RendersInARequest
{
    use WaitsForAProcess;

    #[InjectAsFactory(of: MarkedContract::class)]
    protected ContractFactoryInterface $contracts;

    #[InjectAsFactory(of: HeavyContract::class)]
    protected ContractFactoryInterface $unmarkedContracts;

    #[InjectAsReadonly]
    protected Renderer $renderer;

    #[InjectAsReadonly(optional: true)]
    protected ?MarkedContract $contract = null;

    #[InjectAsReadonly]
    protected ContainerInterface $container;

    #[InjectAsReadonly]
    protected HeavyContract $unmarked;

    protected ?Renderer $handedOver = null;

    /** @return list<mixed> */
    public function handle(string $file): array
    {
        return [
            new \Imagick($file),
            new \ImagickPixel('white'),
            \Imagick::queryFormats(),
            shell_exec('ls'),
            `ls`,
            proc_open(['ls'], [], $pipes),
            pcntl_fork(),
            // Asked for another function than the one it calls.
            function_exists('mb_strlen') && pcntl_alarm(1) > 0,
            // A name in a cache, not the class.
            $this->container->get(Renderer::KEY),
            $this->container->get(Renderer::class),
            Renderer::version(),
            \Symfony\Component\Process\Process::fromShellCommandline('ls'),
            (static fn (): mixed => popen('ls', 'r'))(),
        ];
    }
}
