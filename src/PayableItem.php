<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment;

/** One line of a payable; price in whole rupiah. */
final readonly class PayableItem
{
    public function __construct(
        public string $name,
        public int $price,
        public int $quantity = 1,
        public ?string $id = null,
    ) {}

    public function total(): int
    {
        return $this->price * $this->quantity;
    }
}
