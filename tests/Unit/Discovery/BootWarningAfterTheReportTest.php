<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Discovery;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Discovery\BootDiagnostics;
use Semitexa\Core\Log\LoggerInterface;
use Semitexa\Core\Log\StaticLoggerBridge;

/**
 * The report is printed when the container is built. What is found later, as a worker starts or a
 * service is first used, was added to a list nobody prints: a tenant layer that failed, webhooks
 * whose replays are not checked.
 */
final class BootWarningAfterTheReportTest extends TestCase
{
    /** @var list<string> */
    private array $logged = [];

    /** @var list<array<mixed>> what was given with each */
    private array $context = [];

    /** @var list<array{\ReflectionProperty, mixed}> */
    private array $before = [];

    private string|false $errorLogBefore = false;

    private string $errorLog = '';

    protected function setUp(): void
    {
        foreach ([[BootDiagnostics::class, 'current'], [StaticLoggerBridge::class, 'logger']] as [$class, $name]) {
            $property = new \ReflectionProperty($class, $name);
            $this->before[] = [$property, $property->getValue()];
        }
        $log = $this->createStub(LoggerInterface::class);
        $log->method('warning')->willReturnCallback(function (string $message, array $context = []): void {
            [$this->logged[], $this->context[]] = [$message, $context];
        });
        StaticLoggerBridge::set($log);
        $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'semitexa-boot-');
        $this->errorLogBefore = ini_set('error_log', $this->errorLog);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->errorLogBefore);
        @unlink($this->errorLog);
        foreach ($this->before as [$property, $value]) {
            $property->setValue(null, $value);
        }
    }

    #[Test]
    public function an_invalid_usage_is_said_at_once_and_kept(): void
    {
        $boot = $this->boot(BootDiagnostics::VERBOSITY_SUMMARY);
        $boot->invalidUsage('Early', 'while the container is built');
        self::assertSame([], $this->logged, 'the report says it');
        $boot->finalize();
        self::assertSame([], $this->logged);

        $boot->invalidUsage('Tenancy', 'its isolation layer is absent', new \DomainException('boom'));

        self::assertSame(['[Tenancy] its isolation layer is absent'], $this->logged);
        self::assertSame([\DomainException::class], array_column($this->context, 'exception'));
        self::assertCount(2, $boot->getWarnings());
    }

    /** A build with nothing to report ends the same way. */
    #[Test]
    public function so_it_is_after_a_report_with_nothing_in_it(): void
    {
        $boot = $this->boot(BootDiagnostics::VERBOSITY_SUMMARY);
        $boot->finalize(strict: true);

        $boot->invalidUsage('Webhooks', 'replays are not checked');

        self::assertCount(1, $this->logged, 'said, and nothing thrown at a request');
    }

    /** The one that adds the warning goes on, as it did when the warning was only kept. */
    #[Test]
    public function a_log_that_fails_does_not_fail_what_runs_by_then(): void
    {
        $log = $this->createMock(LoggerInterface::class);
        $log->expects(self::once())->method('warning')->willThrowException(new \RuntimeException('the disk is full'));
        StaticLoggerBridge::set($log);
        $boot = $this->boot(BootDiagnostics::VERBOSITY_SUMMARY);
        $boot->finalize();

        $boot->invalidUsage('Tenancy', 'its isolation layer is absent');

        $said = (string) file_get_contents($this->errorLog);
        self::assertStringContainsString('[Tenancy] its isolation layer is absent', $said);
        self::assertStringContainsString('the disk is full', $said);
        self::assertCount(1, $boot->getWarnings());
    }

    #[Test]
    public function a_skip_is_said_only_to_who_asked_for_every_warning(): void
    {
        $boot = $this->boot(BootDiagnostics::VERBOSITY_SUMMARY);
        $boot->finalize();
        $boot->skip('Orm', 'warmup skipped');
        self::assertSame('', (string) file_get_contents($this->errorLog));

        $boot->setVerbosity(BootDiagnostics::VERBOSITY_VERBOSE);
        $boot->skip('Orm', 'warmup skipped again');
        self::assertStringContainsString('[skip][Orm] warmup skipped again', (string) file_get_contents($this->errorLog));
        self::assertSame([], $this->logged);
    }

    #[Test]
    public function a_silent_boot_stays_silent(): void
    {
        $boot = $this->boot(BootDiagnostics::VERBOSITY_SILENT);
        $boot->finalize();
        $boot->invalidUsage('Tenancy', 'its isolation layer is absent');
        $boot->skip('Orm', 'warmup skipped');

        self::assertSame([], $this->logged);
        self::assertSame('', (string) file_get_contents($this->errorLog));
        self::assertCount(2, $boot->getWarnings());
    }

    private function boot(int $verbosity): BootDiagnostics
    {
        $boot = BootDiagnostics::begin();
        $boot->setVerbosity($verbosity);

        return $boot;
    }
}
