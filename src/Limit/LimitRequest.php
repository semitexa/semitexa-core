<?php

declare(strict_types=1);

namespace Semitexa\Core\Limit;

/**
 * What an app asks before a costly action: may this account take $amount more
 * of the limit named $key. The key is one the app declares with
 * {@see AsLimitKey}, so a product can see what it is able to limit.
 */
final readonly class LimitRequest
{
    public function __construct(
        /** The account acting; '' when nobody is signed in (a guest, a machine caller). */
        public string $accountId,
        /** A declared limit key, such as `notes.created`. */
        public string $key,
        /** How much of it the action takes; one by default. */
        public int $amount = 1,
    ) {
        if (!AsLimitKey::isValidKey($key)) {
            throw new \InvalidArgumentException("A limit key is lowercase words joined by dots, dashes or underscores, such as 'notes.created'; got '{$key}'.");
        }
        if ($amount < 1) {
            throw new \InvalidArgumentException("A limit request takes an amount of at least 1; got {$amount}.");
        }
    }
}
