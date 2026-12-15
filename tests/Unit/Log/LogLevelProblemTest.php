<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Log;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Semitexa\Core\Log\LogLevel;
use Semitexa\Core\Log\LogLevelDoctorCheck;
use Semitexa\Core\Support\DoctorStatus;

/** idea-log-level-typo-reported */
final class LogLevelProblemTest extends TestCase
{
    #[Test]
    public function a_name_that_is_not_a_level_is_named_with_the_levels(): void
    {
        foreach (['warn', 'trace', 'verbose'] as $raw) {
            self::assertSame(
                "LOG_LEVEL: '{$raw}' is not a level (debug, info, notice, warning, error, critical); the default is used.",
                LogLevel::problemWith($raw),
            );
        }
    }

    #[Test]
    public function a_level_or_nothing_set_is_no_problem(): void
    {
        foreach ([null, '', '  ', 'warning', ' Debug ', 'CRITICAL'] as $raw) {
            self::assertNull(LogLevel::problemWith($raw), var_export($raw, true));
        }
    }

    #[Test]
    public function the_doctor_warns_on_a_typo_and_passes_otherwise(): void
    {
        $typo = LogLevelDoctorCheck::verdict('trace');
        self::assertSame(DoctorStatus::Warn, $typo->status);
        self::assertStringContainsString("'trace' is not a level", $typo->message);

        self::assertSame(DoctorStatus::Pass, LogLevelDoctorCheck::verdict('info')->status);
        self::assertSame(DoctorStatus::Pass, LogLevelDoctorCheck::verdict(null)->status);
    }
}
