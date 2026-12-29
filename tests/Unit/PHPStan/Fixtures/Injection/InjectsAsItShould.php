<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\Injection;

use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Event\EventExecution;
use Semitexa\Core\Log\LoggerInterface;

#[AsEventListener(event: \stdClass::class, execution: EventExecution::Sync)]
final class InjectsAsItShould
{
    #[InjectAsReadonly]
    protected LoggerInterface $logger;

    #[Config(env: 'NUMBER')]
    protected int $number;

    #[Config(env: 'EXECUTION')]
    protected EventExecution $execution;

    /** @var list<string> */
    private array $own = [];

    public string $open = '';
}
