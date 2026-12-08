<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http\Fixtures;

final class HydratorNumberFixturePayload
{
    public ?string $extId = null;

    public ?string $amount = null;

    public ?int $count = null;

    public function setExtId(?string $extId): void
    {
        $this->extId = $extId;
    }

    public function setAmount(?string $amount): void
    {
        $this->amount = $amount;
    }

    public function setCount(?int $count): void
    {
        $this->count = $count;
    }
}
