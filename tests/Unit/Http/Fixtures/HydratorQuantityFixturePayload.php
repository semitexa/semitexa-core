<?php

declare(strict_types=1);

namespace Semitexa\Core\Tests\Unit\Http\Fixtures;

final class HydratorQuantityFixturePayload
{
    public int $qty = 1;

    public float $price = 9.5;

    public ?int $note = 7;

    public bool $agree = true;

    public function setQty(int $qty): void
    {
        $this->qty = $qty;
    }

    public function setPrice(float $price): void
    {
        $this->price = $price;
    }

    public function setNote(?int $note): void
    {
        $this->note = $note;
    }

    public function setAgree(bool $agree): void
    {
        $this->agree = $agree;
    }
}
