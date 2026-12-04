<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Livewire;

use Digitalku\Modules\Payment\Models\Transaction;
use Digitalku\Modules\Payment\Payment;
use Digitalku\Modules\Payment\PaymentException;
use Digitalku\Modules\Payment\PaymentRegistry;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Drawer with one transaction: details, status history and the last notification as received. */
class TransactionDetail extends Component
{
    #[Locked]
    public ?int $transactionId = null;

    /** @param  array<string, mixed>  $params */
    public function open(array $params = []): void
    {
        Gate::authorize('payment.transactions.view');
        $id = $params['id'] ?? null;
        $this->transactionId = is_numeric($id) ? (int) $id : null;
    }

    public function recheck(): void
    {
        Gate::authorize('payment.transactions.view');
        $trx = $this->transactionId !== null ? Transaction::query()->find($this->transactionId) : null;
        if ($trx !== null) {
            $this->dispatch('dk-toast', ...self::recheckTransaction($trx));
            $this->dispatch('dk-form-saved'); // refreshes the table
        }
    }

    /**
     * Ask Midtrans again; toast arguments for the result.
     *
     * @return array{message: string, type: string}
     */
    public static function recheckTransaction(Transaction $trx): array
    {
        try {
            $trx = app(Payment::class)->check($trx, 'manual');
        } catch (PaymentException $e) {
            return ['message' => $e->getMessage(), 'type' => 'danger'];
        }

        return ['message' => __('payment::payment.rechecked', ['status' => __('payment::payment.statuses.'.$trx->status)]), 'type' => 'success'];
    }

    public function render(): View
    {
        $trx = $this->transactionId !== null ? Transaction::query()->with(['events' => fn ($q) => $q->orderByDesc('id')])->find($this->transactionId) : null;

        return view('payment::livewire.transaction-detail', [
            'trx' => $trx,
            'typeLabel' => $trx !== null ? app(PaymentRegistry::class)->label($trx->type) : null,
        ]);
    }
}
