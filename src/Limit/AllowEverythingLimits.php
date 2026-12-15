<?php

declare(strict_types=1);

namespace Semitexa\Core\Limit;

use Semitexa\Core\Attribute\SatisfiesServiceContract;

/**
 * The bundled answer: nothing is limited until a product binds its own
 * {@see LimitsInterface}. Any module's implementation wins over this one.
 */
#[SatisfiesServiceContract(of: LimitsInterface::class)]
final class AllowEverythingLimits implements LimitsInterface
{
    public function check(LimitRequest $request): LimitDecision
    {
        return LimitDecision::allow();
    }
}
