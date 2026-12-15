<?php

declare(strict_types=1);

namespace Semitexa\Core\Limit;

/**
 * Whether an account may take more of a named limit. An app or a tool asks
 * before a costly action and does not act on a refusal.
 *
 * The framework owns the question and leaves the answer to the product: the
 * bundled {@see AllowEverythingLimits} allows everything, and a product binds
 * its own implementation with `#[SatisfiesServiceContract(of: LimitsInterface::class)]`
 * (plans, quotas, trials are the product's; none of them is here).
 */
interface LimitsInterface
{
    public function check(LimitRequest $request): LimitDecision;
}
