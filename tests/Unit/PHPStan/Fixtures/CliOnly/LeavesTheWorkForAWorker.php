<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\CliOnly;

use Psr\Container\ContainerInterface;

final class LeavesTheWorkForAWorker
{
    public function __construct(private ContainerInterface $container) {}

    /** @return array<string, mixed> */
    public function handle(): array
    {
        return [
            'there is an imagick' => class_exists(\Imagick::class),
            'job' => Renderer::class,
            'service' => $this->container->get(HeavyContract::class),
            'callable' => $this->container->get(...),
            'a method of that name' => $this->exec('SELECT 1'),
        ];
    }

    private function exec(string $sql): string
    {
        return $sql;
    }
}
