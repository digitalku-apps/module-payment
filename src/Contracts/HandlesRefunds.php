<?php

declare(strict_types=1);

namespace Digitalku\Modules\Payment\Contracts;

use Digitalku\Modules\Payment\Models\Transaction;

/**
 * Optional for a PayableResolver: told once when a paid transaction is
 * refunded at the provider (refund or partial_refund; see $transaction->status).
 * Best effort: errors are reported, not retried.
 */
interface HandlesRefunds
{
    public function refunded(string $payableId, Transaction $transaction): void;
}
