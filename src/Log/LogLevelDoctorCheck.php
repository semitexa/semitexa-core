<?php

declare(strict_types=1);

namespace Semitexa\Core\Log;

use Semitexa\Core\Attribute\AsDoctorCheck;
use Semitexa\Core\Contract\DoctorCheckInterface;
use Semitexa\Core\Environment;
use Semitexa\Core\Support\DoctorResult;

/**
 * A LOG_LEVEL that is not a level (`warn`, `trace`) falls back to the
 * default: on prod that is `warning`, so `LOG_LEVEL=trace` set to see more
 * shows less, and nothing said why.
 */
#[AsDoctorCheck(name: 'log.level', package: 'semitexa/core', settings: ['LOG_LEVEL'])]
final class LogLevelDoctorCheck implements DoctorCheckInterface
{
    public function run(): DoctorResult
    {
        return self::verdict(Environment::getEnvValue('LOG_LEVEL'));
    }

    public static function verdict(?string $raw): DoctorResult
    {
        $problem = LogLevel::problemWith($raw);
        if ($problem !== null) {
            return DoctorResult::warn($problem, 'Set LOG_LEVEL to one of the names listed, or remove it to keep the default.');
        }

        return DoctorResult::pass($raw === null || trim($raw) === '' ? 'LOG_LEVEL is not set; the default is used.' : "LOG_LEVEL is '" . trim($raw) . "'.");
    }
}
