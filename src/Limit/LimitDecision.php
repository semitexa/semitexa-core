<?php

declare(strict_types=1);

namespace Semitexa\Core\Limit;

/**
 * The answer to a {@see LimitRequest}: allowed, or refused with a reason the
 * app can show the person ("You have used your 50 notes this month.").
 */
final readonly class LimitDecision
{
    private function __construct(
        public bool $allowed,
        /** For the person; '' when allowed. */
        public string $reason,
    ) {}

    public static function allow(): self
    {
        return new self(true, '');
    }

    public static function refuse(string $reason): self
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('A refusal says why, for the person who was refused.');
        }

        return new self(false, $reason);
    }
}
