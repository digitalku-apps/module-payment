<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment;

use Digitalku\Core\Support\Label;
use Digitalku\Modules\Payment\Contracts\PayableResolver;
use Illuminate\Contracts\Container\Container;

/**
 * Payable types the apps registered: type key → resolver class (+ label for the admin list).
 *
 *   $this->callAfterResolving(PaymentRegistry::class, fn (PaymentRegistry $r) =>
 *       $r->payable('siakad.tagihan', TagihanPayable::class, 'siakad::keuangan.tagihan'));
 */
class PaymentRegistry
{
    /** @var array<string, array{resolver: class-string<PayableResolver>, label: Label|null}> */
    private array $types = [];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  class-string<PayableResolver>  $resolver
     * @param  string|array<string, string>|null  $label  translation key or locale => text
     */
    public function payable(string $type, string $resolver, string|array|null $label = null): self
    {
        $this->types[$type] = ['resolver' => $resolver, 'label' => $label !== null ? Label::from($label) : null];

        return $this;
    }

    public function has(string $type): bool
    {
        return isset($this->types[$type]);
    }

    /** @throws PaymentException for an unknown type */
    public function resolver(string $type): PayableResolver
    {
        if (! $this->has($type)) {
            throw new PaymentException(__('payment::payment.errors.unknown_type', ['type' => $type]));
        }
        $resolver = $this->container->make($this->types[$type]['resolver']);
        if (! $resolver instanceof PayableResolver) {
            throw new PaymentException(__('payment::payment.errors.unknown_type', ['type' => $type]));
        }

        return $resolver;
    }

    public function label(string $type): string
    {
        return $this->types[$type]['label']?->resolve() ?? $type;
    }

    /** @return array<string, string> type => label */
    public function types(): array
    {
        return collect($this->types)->mapWithKeys(fn ($t, $type) => [$type => $this->label($type)])->all();
    }
}
