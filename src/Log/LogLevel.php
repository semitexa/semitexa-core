<?php

declare(strict_types=1);

namespace Semitexa\Core\Log;

/**
 * Log levels (lower value = more verbose). Used to compare minimum level.
 */
final class LogLevel
{
    public const DEBUG = 0;
    public const INFO = 1;
    public const NOTICE = 2;
    public const WARNING = 3;
    public const ERROR = 4;
    public const CRITICAL = 5;

    private const NAME_TO_VALUE = [
        'debug' => self::DEBUG,
        'info' => self::INFO,
        'notice' => self::NOTICE,
        'warning' => self::WARNING,
        'error' => self::ERROR,
        'critical' => self::CRITICAL,
    ];

    public static function toValue(string $name): int
    {
        $key = strtolower(trim($name));
        return self::NAME_TO_VALUE[$key] ?? self::DEBUG;
    }

    public static function isValid(string $name): bool
    {
        return isset(self::NAME_TO_VALUE[strtolower(trim($name))]);
    }

    /**
     * What is wrong with a LOG_LEVEL value, or null when it is a level or is
     * not set. `warn` or `trace` fell back to the default in silence, while a
     * LOG_CHANNELS typo has been named for a while.
     */
    public static function problemWith(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '' || self::isValid($raw)) {
            return null;
        }

        return sprintf(
            "LOG_LEVEL: '%s' is not a level (%s); the default is used.",
            $raw,
            implode(', ', array_keys(self::NAME_TO_VALUE)),
        );
    }
}
