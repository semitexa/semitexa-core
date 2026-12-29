<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\PHPStan\Fixtures\Injection;

use Semitexa\Core\Attribute as Mark;
use Semitexa\Core\Attribute\AsEventListener;
use Semitexa\Core\Attribute\Config as Setting;
use Semitexa\Core\Attribute\InjectAsFactory;
use Semitexa\Core\Attribute\InjectAsMutable;
use Semitexa\Core\Attribute\InjectAsReadonly;
use Semitexa\Core\Log\LoggerInterface;

/** What the rules on injection refuse, by an imported, an aliased and a partly written name. */
#[AsEventListener(event: \stdClass::class)]
final class InjectsWrongly
{
    use InjectsInATrait;

    #[InjectAsReadonly]
    private LoggerInterface $private;

    #[Mark\InjectAsMutable]
    public LoggerInterface $public;

    #[Setting(env: 'PRIVATE')]
    private string $privateSetting;

    #[InjectAsReadonly]
    protected int $number;

    #[InjectAsMutable]
    protected array $list;

    #[InjectAsFactory]
    protected string $text;

    #[Setting(env: 'LIST')]
    protected array $settings;

    #[Setting(env: 'SERVICE')]
    protected LoggerInterface $service;
}
