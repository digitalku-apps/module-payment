<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment;

/**
 * What a PayableResolver wants charged. Amount in whole rupiah (IDR).
 * When items are given their total must equal the amount; without items one
 * line with the description is sent. expiresAt caps how long the payment
 * stays open (e.g. an order's payment deadline); the setting is the default.
 */
final readonly class Payable
{
    /** @param  list<PayableItem>  $items */
    public function __construct(
        public int $amount,
        public string $description,
        public string $returnUrl,
        public ?string $customerName = null,
        public ?string $customerEmail = null,
        public ?string $customerPhone = null,
        public array $items = [],
        public ?\DateTimeInterface $expiresAt = null,
    ) {}

    /**
     * Lines to send: the given items, or one line for the whole amount.
     *
     * @return list<PayableItem>
     */
    public function lines(): array
    {
        return $this->items !== [] ? $this->items : [new PayableItem($this->description, $this->amount)];
    }

    /** @throws PaymentException when the amount or the item total is wrong */
    public function validate(): void
    {
        if ($this->amount < 1) {
            throw new PaymentException(__('payment::payment.errors.invalid_amount'));
        }
        $total = array_sum(array_map(fn (PayableItem $i) => $i->total(), $this->lines()));
        if ($total !== $this->amount) {
            throw new PaymentException(__('payment::payment.errors.items_mismatch'));
        }
        if ($this->expiresAt !== null && $this->expiresAt->getTimestamp() < time() + 60) {
            throw new PaymentException(__('payment::payment.errors.refused'), refused: true);
        }
    }
}
