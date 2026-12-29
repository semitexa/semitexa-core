<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\Injection;

use Semitexa\Core\Attribute\Config;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\LoggerInterface;

trait InjectsInATrait
{
    #[InjectAsReadonly]
    protected LoggerInterface $inTrait;

    #[Config(env: 'IN_TRAIT')]
    protected string $settingInTrait;

    protected string $plainInTrait = '';
}
